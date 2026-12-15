<?php

namespace Razorpay\Api\Keyless;

use Razorpay\Api\Errors\KeylessError;

/**
 * Exchanges a workload assertion for a DPoP-bound temporary credential at
 * POST /v3/token, caches it, and renews it at about two-thirds of its lifetime.
 *
 * PHP is per-request, so state lives in two places:
 *  - process statics: one sender key per algorithm and the token cache. In a
 *    long-running worker these survive across jobs; under PHP-FPM / mod_php
 *    they last one request, so each request makes a new key and exchanges.
 *  - optional PSR-16 cache (option `cache`): the token entry only, keyed by
 *    mode/client/account/scopes/thumbprint. The private key is never written
 *    anywhere; a process that restarts has a new key (new thumbprint), so it
 *    can never pick up another process's entry and exchanges again.
 */
class CredentialProvider
{
    const DEFAULT_EXCHANGE_URL = 'https://auth.razorpay.com/v3/token';
    const CLIENT_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
    const MODES = array('test', 'live');
    const RENEW_FRACTION = 0.6666666666666666; // 2/3
    const RENEW_JITTER = 0.05; // up to 5% of the lifetime earlier
    const MAX_SCOPES = 20;
    const DAY_MS = 86400000;
    const CACHE_PREFIX = 'rzp_keyless_';

    /** @var array alg => ['key' => SenderKey, 'bornAt' => ms] */
    private static $keys = array();

    /** @var array cache key => entry */
    private static $tokens = array();

    private $clientId;
    private $mode;
    private $scopes;
    private $accountId;
    private $exchangeUrl;
    private $algorithm;
    private $contentHashes;
    private $tokenSource;
    private $http;
    private $now;
    private $sleep;
    private $random;
    private $cache;
    private $maxAttempts;
    private $baseBackoffMs;
    private $maxBackoffMs;
    private $maxKeyAgeMs;
    private $clockOffsetMs = 0;

    /**
     * clientId, mode ('test' | 'live'), scopes, accountId (connected apps only),
     * tokenSource: callable(['jkt' => thumbprint]) -> assertion.
     * Tunables (tests inject them): exchangeUrl, httpClient, algorithm, contentHashes, cache,
     * now (ms), sleep (ms), random, maxAttempts, baseBackoffMs, maxBackoffMs, maxKeyAgeMs, timeout.
     */
    public function __construct(array $opts)
    {
        if (empty($opts['clientId'])) {
            throw new \InvalidArgumentException('clientId is mandatory for keyless auth');
        }
        if (!isset($opts['mode']) || !in_array($opts['mode'], self::MODES, true)) {
            throw new \InvalidArgumentException("mode must be 'test' or 'live'");
        }
        if (!isset($opts['tokenSource']) || !is_callable($opts['tokenSource'])) {
            throw new \InvalidArgumentException('tokenSource must be callable');
        }
        $this->clientId = (string) $opts['clientId'];
        $this->mode = $opts['mode'];
        $this->scopes = self::normaliseScopes(isset($opts['scopes']) ? $opts['scopes'] : array());
        $this->accountId = !empty($opts['accountId']) ? (string) $opts['accountId'] : null;
        $this->exchangeUrl = !empty($opts['exchangeUrl']) ? $opts['exchangeUrl'] : self::DEFAULT_EXCHANGE_URL;
        $this->algorithm = !empty($opts['algorithm']) ? $opts['algorithm'] : Dpop::DEFAULT_ALG;
        if (!in_array($this->algorithm, Dpop::ALLOWED_ALGS, true)) {
            throw new \InvalidArgumentException("algorithm must be 'RS256' or 'ES256'");
        }
        $this->contentHashes = isset($opts['contentHashes']) && $opts['contentHashes'] === true;
        $this->tokenSource = $opts['tokenSource'];
        $timeout = isset($opts['timeout']) ? $opts['timeout'] : 10;
        $this->http = isset($opts['httpClient']) ? $opts['httpClient'] : self::defaultHttpClient($timeout);
        $this->now = isset($opts['now']) ? $opts['now'] : function () {
            return (int) floor(microtime(true) * 1000);
        };
        $this->sleep = isset($opts['sleep']) ? $opts['sleep'] : function ($ms) {
            usleep((int) $ms * 1000);
        };
        $this->random = isset($opts['random']) ? $opts['random'] : function () {
            return mt_rand() / mt_getrandmax();
        };
        $this->cache = isset($opts['cache']) ? $opts['cache'] : null;
        if ($this->cache !== null && !(method_exists($this->cache, 'get') && method_exists($this->cache, 'set'))) {
            throw new \InvalidArgumentException('cache must be a PSR-16 cache (get / set)');
        }
        $this->maxAttempts = isset($opts['maxAttempts']) ? (int) $opts['maxAttempts'] : 3;
        $this->baseBackoffMs = isset($opts['baseBackoffMs']) ? (int) $opts['baseBackoffMs'] : 200;
        $this->maxBackoffMs = isset($opts['maxBackoffMs']) ? (int) $opts['maxBackoffMs'] : 5000;
        $this->maxKeyAgeMs = isset($opts['maxKeyAgeMs']) ? (int) $opts['maxKeyAgeMs'] : self::DAY_MS;
    }

    public static function normaliseScopes($scopes)
    {
        $list = is_array($scopes) ? $scopes : preg_split('/\s+/', (string) $scopes);
        $out = array();
        foreach ($list as $s) {
            $s = trim((string) $s);
            if ($s !== '') {
                $out[$s] = true;
            }
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);
        if (count($out) > self::MAX_SCOPES) {
            throw new \InvalidArgumentException('at most ' . self::MAX_SCOPES . ' scopes per credential');
        }
        return $out;
    }

    /** @internal tests only: forget process-level keys and tokens (simulates a new process). */
    public static function resetProcessState($keepKeys = false)
    {
        if (!$keepKeys) {
            self::$keys = array();
        }
        self::$tokens = array();
    }

    public function contentHashes()
    {
        return $this->contentHashes;
    }

    public function nowMs()
    {
        return (int) call_user_func($this->now);
    }

    /** Server-corrected time for proof iat. */
    public function nowSeconds()
    {
        return (int) floor(($this->nowMs() + $this->clockOffsetMs) / 1000);
    }

    /** Sets the offset from a response's Date header. Returns true if it moved. */
    public function adjustClock($dateHeader)
    {
        if (!$dateHeader) {
            return false;
        }
        // A repeated Date header arrives joined ("<date>, <date>"); use the last IMF-fixdate.
        $dateHeader = (string) $dateHeader;
        if (preg_match_all('/[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT/', $dateHeader, $m) > 1) {
            $dateHeader = end($m[0]);
        }
        $t = strtotime($dateHeader);
        if ($t === false) {
            return false;
        }
        $offset = $t * 1000 - $this->nowMs();
        $changed = abs($offset - $this->clockOffsetMs) >= 1000;
        $this->clockOffsetMs = $offset;
        return $changed;
    }

    /** @return SenderKey the process sender key for this algorithm, rotated after maxKeyAgeMs. */
    public function senderKey()
    {
        $t = $this->nowMs();
        $cur = isset(self::$keys[$this->algorithm]) ? self::$keys[$this->algorithm] : null;
        if ($cur === null || $t - $cur['bornAt'] >= $this->maxKeyAgeMs) {
            $cur = array('key' => new SenderKey($this->algorithm), 'bornAt' => $t);
            self::$keys[$this->algorithm] = $cur;
        }
        return $cur['key'];
    }

    /**
     * Everything that decides which credential may be used. The thumbprint pins
     * the credential to the key that can prove possession of it.
     */
    public function cacheKey(SenderKey $key)
    {
        return Dpop::json(array($this->mode, $this->clientId, $this->accountId, $this->scopes, $key->getThumbprint()));
    }

    /** @return array ['accessToken', 'key' => SenderKey, 'expiresAt', ...] usable now. */
    public function getCredential()
    {
        $key = $this->senderKey();
        $k = $this->cacheKey($key);
        $t = $this->nowMs();
        $entry = isset(self::$tokens[$k]) ? self::$tokens[$k] : $this->loadShared($k);
        if ($entry !== null && $t < $entry['renewAt']) {
            return $entry + array('key' => $key);
        }
        if ($entry !== null && $t < $entry['expiresAt']) {
            // Renewal window: try to renew; on failure keep serving the current one.
            if ($t >= $entry['nextAttemptAt']) {
                try {
                    return $this->renew($k, $key);
                } catch (KeylessError $e) {
                    $entry['failures'] += 1;
                    $entry['nextAttemptAt'] = $this->nowMs() + $this->backoff($entry['failures']);
                    self::$tokens[$k] = $entry;
                }
            }
            return $entry + array('key' => $key);
        }
        unset(self::$tokens[$k]);
        return $this->renew($k, $key);
    }

    private function renew($k, SenderKey $key)
    {
        $entry = $this->exchangeWithRetry($key);
        self::$tokens[$k] = $entry;
        $this->storeShared($k, $entry);
        return $entry + array('key' => $key);
    }

    private function sharedKey($k)
    {
        return self::CACHE_PREFIX . hash('sha256', $k);
    }

    private function loadShared($k)
    {
        if ($this->cache === null) {
            return null;
        }
        try {
            $v = $this->cache->get($this->sharedKey($k));
        } catch (\Throwable $e) {
            return null; // a cache outage must not break requests
        }
        if (!is_array($v) || !isset($v['accessToken'], $v['expiresAt'], $v['renewAt'], $v['jkt'])) {
            return null;
        }
        $v['nextAttemptAt'] = 0;
        $v['failures'] = 0;
        self::$tokens[$k] = $v;
        return $v;
    }

    private function storeShared($k, array $entry)
    {
        if ($this->cache === null) {
            return;
        }
        $ttl = (int) floor(($entry['expiresAt'] - $this->nowMs()) / 1000);
        if ($ttl <= 0) {
            return;
        }
        // Token entry only: no key material ever goes to the shared cache.
        $data = array(
            'accessToken' => $entry['accessToken'],
            'jkt' => $entry['jkt'],
            'scope' => $entry['scope'],
            'accountId' => $entry['accountId'],
            'obtainedAt' => $entry['obtainedAt'],
            'expiresAt' => $entry['expiresAt'],
            'renewAt' => $entry['renewAt'],
        );
        try {
            $this->cache->set($this->sharedKey($k), $data, $ttl);
        } catch (\Throwable $e) {
            // best effort
        }
    }

    private function backoff($attempt)
    {
        $exp = min($this->maxBackoffMs, $this->baseBackoffMs * pow(2, $attempt - 1));
        return (int) floor($exp / 2 + call_user_func($this->random) * $exp / 2);
    }

    private function exchangeWithRetry(SenderKey $key)
    {
        $lastErr = null;
        $skewRetried = false;
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                return $this->exchangeOnce($key);
            } catch (KeylessError $err) {
                $lastErr = $err;
                if (!$err->isRetryable() || $attempt === $this->maxAttempts) {
                    break;
                }
                if ($err->clockSkew) {
                    if ($skewRetried) {
                        break;
                    }
                    $skewRetried = true;
                    continue; // clock already corrected; retry at once
                }
                $wait = $err->retryAfterMs !== null
                    ? min($err->retryAfterMs, $this->maxBackoffMs)
                    : $this->backoff($attempt);
                call_user_func($this->sleep, $wait);
            }
        }
        throw $lastErr;
    }

    private function exchangeOnce(SenderKey $key)
    {
        // A fresh assertion per attempt: the exchange refuses a reused assertion jti.
        // The thumbprint lets the source bind the assertion to this key (AWS request tag).
        $assertion = call_user_func($this->tokenSource, array('jkt' => $key->getThumbprint()));
        $form = array(
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_assertion_type' => self::CLIENT_ASSERTION_TYPE,
            'client_assertion' => $assertion,
            'mode' => $this->mode,
        );
        if ($this->scopes) {
            $form['scope'] = implode(' ', $this->scopes);
        }
        if ($this->accountId !== null) {
            $form['account_id'] = $this->accountId;
        }
        $body = http_build_query($form, '', '&');
        $proof = Dpop::createProof(array(
            'key' => $key, 'method' => 'POST', 'url' => $this->exchangeUrl, 'iat' => $this->nowSeconds(),
        ));
        $sentAt = $this->nowMs();
        try {
            $res = call_user_func($this->http, 'POST', $this->exchangeUrl, array(
                'Content-Type' => 'application/x-www-form-urlencoded',
                'DPoP' => $proof,
                'Accept' => 'application/json',
            ), $body);
        } catch (\Throwable $e) {
            $res = null;
        }
        $status = is_array($res) && isset($res['status']) ? (int) $res['status'] : 0;
        if ($status < 200 || $status >= 300) {
            throw $this->exchangeError($status, $res);
        }
        return $this->parseResponse($res, $key, $sentAt);
    }

    private static function header(array $res, $name)
    {
        if (!isset($res['headers']) || !is_array($res['headers'])) {
            return null;
        }
        foreach ($res['headers'] as $k => $v) {
            if (strtolower($k) === $name) {
                return is_array($v) ? implode(', ', $v) : $v;
            }
        }
        return null;
    }

    private function exchangeError($status, $res)
    {
        if ($status === 0) {
            return new KeylessError('token exchange failed: network error', 'KEYLESS_EXCHANGE_UNAVAILABLE', 503, null, true);
        }
        $body = json_decode(isset($res['body']) ? (string) $res['body'] : '', true);
        $body = is_array($body) ? $body : array();
        $oauthError = isset($body['error']) && is_string($body['error']) ? $body['error'] : 'exchange_error';
        $err = new KeylessError("token exchange failed: $status $oauthError", $oauthError, $status,
            isset($body['rzp_code']) ? $body['rzp_code'] : null, $status === 429 || $status >= 500);
        if ($status === 429) {
            $ra = self::header($res, 'retry-after');
            if ($ra !== null && is_numeric($ra) && $ra >= 0) {
                $err->retryAfterMs = (int) ($ra * 1000);
            }
        }
        // A stale proof is the one 400 worth retrying, after taking the server's clock.
        if ($status === 400 && $oauthError === 'invalid_dpop_proof' && $this->adjustClock(self::header($res, 'date'))) {
            $err->setRetryable(true);
            $err->clockSkew = true;
        }
        return $err;
    }

    private static function decodeJwtPayload($token)
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 3) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $v = $json === false ? null : json_decode($json, true);
        return is_array($v) ? $v : null;
    }

    private function parseResponse(array $res, SenderKey $key, $sentAt)
    {
        $b = json_decode(isset($res['body']) ? (string) $res['body'] : '', true);
        $bad = function ($why) {
            return new KeylessError("token exchange returned an unusable credential: $why", 'KEYLESS_BAD_CREDENTIAL', 502);
        };
        if (!is_array($b) || !isset($b['access_token']) || !is_string($b['access_token']) || $b['access_token'] === '') {
            throw $bad('no access_token');
        }
        if (!isset($b['token_type']) || strtolower((string) $b['token_type']) !== 'dpop') {
            throw $bad('token_type is not DPoP');
        }
        $lifetimeS = isset($b['expires_in']) && is_numeric($b['expires_in']) ? (float) $b['expires_in'] : 0;
        if ($lifetimeS <= 0) {
            throw $bad('no expires_in');
        }
        // Never accept a credential for a different merchant than asked for.
        if ($this->accountId !== null && !empty($b['razorpay_account_id']) && $b['razorpay_account_id'] !== $this->accountId) {
            throw $bad('razorpay_account_id does not match account_id');
        }
        $claims = self::decodeJwtPayload($b['access_token']);
        if ($claims !== null) {
            if (isset($claims['cnf']['jkt']) && $claims['cnf']['jkt'] !== $key->getThumbprint()) {
                throw $bad('cnf.jkt is not this sender key');
            }
            if (isset($claims['client_id']) && $claims['client_id'] !== $this->clientId) {
                throw $bad('client_id does not match');
            }
            if (isset($claims['mode']) && $claims['mode'] !== $this->mode) {
                throw $bad('mode does not match');
            }
            if ($this->accountId !== null && isset($claims['merchant_id'])
                && $claims['merchant_id'] !== preg_replace('/^acc_/', '', $this->accountId)) {
                throw $bad('merchant_id does not match account_id');
            }
        }
        $lifetimeMs = $lifetimeS * 1000;
        $margin = min(10000, $lifetimeMs / 10);
        return array(
            'accessToken' => $b['access_token'],
            'jkt' => $key->getThumbprint(),
            'scope' => isset($b['scope']) ? $b['scope'] : null,
            'accountId' => !empty($b['razorpay_account_id']) ? $b['razorpay_account_id'] : $this->accountId,
            'obtainedAt' => $sentAt,
            'expiresAt' => (int) ($sentAt + $lifetimeMs - $margin),
            'renewAt' => (int) ($sentAt + $lifetimeMs * self::RENEW_FRACTION
                - call_user_func($this->random) * self::RENEW_JITTER * $lifetimeMs),
            'nextAttemptAt' => 0,
            'failures' => 0,
        );
    }

    /** Default transport: rmccue/requests, no redirects. Returns ['status', 'headers', 'body']. */
    public static function defaultHttpClient($timeout)
    {
        return function ($method, $url, array $headers, $body) use ($timeout) {
            $requests = class_exists('\WpOrg\Requests\Requests') ? '\WpOrg\Requests\Requests' : '\Requests';
            $r = $requests::request($url, $headers, $body, $method, array(
                'timeout' => $timeout,
                'follow_redirects' => false,
                'data_format' => 'body',
            ));
            $h = array();
            foreach (array('date', 'retry-after', 'content-type', 'www-authenticate') as $name) {
                if (isset($r->headers[$name])) {
                    $h[$name] = $r->headers[$name];
                }
            }
            return array('status' => (int) $r->status_code, 'headers' => $h, 'body' => (string) $r->body);
        };
    }
}
