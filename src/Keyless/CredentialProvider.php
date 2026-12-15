<?php

namespace Razorpay\Api\Keyless;

use Razorpay\Api\Errors\KeylessError;

/**
 * Exchanges a workload assertion for a DPoP-bound temporary credential at
 * POST /v3/token, caches it, and renews it at about two-thirds of its lifetime.
 *
 * Where the credential (sender key + token) lives:
 *  - APCu, when available (ApcuStore): one entry per (mode, client, account,
 *    scopes, algorithm) shared by every worker of the PHP-FPM / mod_php pool,
 *    key and token together; one worker renews at ~2/3 of the lifetime under
 *    an APCu lock while the others keep using the current token. Process
 *    statics keep a copy, so long-running workers (Swoole, RoadRunner, queue
 *    workers) read APCu only when their copy needs renewing.
 *  - otherwise process statics only: one sender key per algorithm and the
 *    token cache. Fine for long-running workers; under PHP-FPM / mod_php they
 *    last one request, so every request makes a new key and calls STS and the
 *    exchange (two extra network calls). A one-time warning says so.
 *  - optional PSR-16 cache (option `cache`, process-statics mode only): the
 *    token entry only, keyed by thumbprint. The private key never goes there,
 *    so a token from it is used only when its jkt and its cnf.jkt are this
 *    process's key.
 * Key material is never written to disk and never logged.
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

    /** @var bool the no-APCu warning was given (process statics: under FPM, per request) */
    private static $warned = false;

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
    /** @var ApcuStore|null */
    private $apcu;
    private $lockWaitMs;
    private $logger;
    private $warnWithoutApcu;
    private $apcuDisabled;

    /**
     * clientId, mode ('test' | 'live'), scopes, accountId (connected apps only),
     * tokenSource: callable(['jkt' => thumbprint]) -> assertion.
     * Tunables (tests inject them): exchangeUrl, httpClient, algorithm, contentHashes, cache,
     * now (ms), sleep (ms), random, maxAttempts, baseBackoffMs, maxBackoffMs, maxKeyAgeMs, timeout.
     * apcu (bool, default: on when available), lockTtlMs (30000), lockWaitMs (3000),
     * logger (PSR-3, optional), warnWithoutApcu (bool, default: true except on the CLI).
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
            throw new \InvalidArgumentException("algorithm must be 'RS256': Razorpay accepts RS256 DPoP proofs only");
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
        $this->lockWaitMs = isset($opts['lockWaitMs']) ? (int) $opts['lockWaitMs'] : 3000;
        $this->logger = isset($opts['logger']) && is_object($opts['logger']) ? $opts['logger'] : null;
        // Default: warn under PHP-FPM / mod_php only; CLI workers are long-running, process memory suits them.
        $this->warnWithoutApcu = isset($opts['warnWithoutApcu']) ? (bool) $opts['warnWithoutApcu'] : PHP_SAPI !== 'cli';
        $useApcu = !isset($opts['apcu']) || $opts['apcu'] !== false;
        $this->apcuDisabled = !$useApcu;
        if ($useApcu && ApcuStore::available()) {
            $this->apcu = new ApcuStore($this->now, isset($opts['lockTtlMs']) ? (int) $opts['lockTtlMs'] : 30000);
        }
    }

    /** @return bool true when credentials are shared through APCu */
    public function usesApcu()
    {
        return $this->apcu !== null;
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

    /** @internal tests only: forget process-level keys and tokens (simulates a new process / request). */
    public static function resetProcessState($keepKeys = false)
    {
        if (!$keepKeys) {
            self::$keys = array();
        }
        self::$tokens = array();
        self::$warned = false;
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
        if ($this->apcu !== null) {
            return $this->getSharedCredential();
        }
        $key = $this->senderKey();
        $k = $this->cacheKey($key);
        $t = $this->nowMs();
        $entry = isset(self::$tokens[$k]) ? self::$tokens[$k] : $this->loadShared($k, $key);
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
        $this->warnWithoutApcuOnce();
        return $this->renew($k, $key);
    }

    /**
     * Forgets a credential the API refused as not bound to its key
     * (dpop_binding_mismatch), here and in APCu, so the next call exchanges.
     */
    public function invalidate($accessToken)
    {
        foreach (self::$tokens as $k => $e) {
            if (hash_equals((string) $e['accessToken'], (string) $accessToken)) {
                unset(self::$tokens[$k]);
            }
        }
        if ($this->apcu !== null) {
            $this->apcu->deleteIfToken($this->apcuKey(), $accessToken);
        }
    }

    private function warnWithoutApcuOnce()
    {
        if (self::$warned || !$this->warnWithoutApcu) {
            return;
        }
        self::$warned = true;
        $msg = 'Razorpay keyless: no shared credential cache (' . ($this->apcuDisabled ? 'apcu option is false' : ApcuStore::whyNotAvailable()) . '). '
            . 'Each PHP-FPM / mod_php request will create a sender key and call AWS STS and the token exchange '
            . 'before the API call. Install and enable APCu (pecl install apcu) to share credentials between workers. '
            . 'Set warnWithoutApcu => false to silence.';
        if ($this->logger !== null && method_exists($this->logger, 'warning')) {
            $this->logger->warning($msg);
        } else {
            error_log($msg);
        }
    }

    // ---- APCu (host-wide) path -------------------------------------------

    /** Everything that decides which credential may be used, except the key (the entry carries it). */
    private function apcuKey()
    {
        return ApcuStore::entryKey(Dpop::json(array($this->mode, $this->clientId, $this->accountId, $this->scopes, $this->algorithm)));
    }

    private function getSharedCredential()
    {
        $k = $this->apcuKey();
        $t = $this->nowMs();
        $local = isset(self::$tokens[$k]) ? self::$tokens[$k] : null;
        if ($local !== null && $t < $local['renewAt']) {
            return $local;
        }
        // Another worker may have renewed already.
        $entry = $this->adoptShared($k, $local);
        if ($entry === null && $local !== null && $t < $local['expiresAt']) {
            $entry = $local; // APCu entry evicted; this process still holds a valid one
        }
        if ($entry !== null && $t < $entry['renewAt']) {
            return $entry;
        }
        if ($entry !== null && $t < $entry['expiresAt']) {
            // Renewal window: one worker renews, the others keep using the current token.
            if ($this->apcu->lock($k)) {
                try {
                    return $this->renewShared($k, $entry);
                } catch (KeylessError $e) {
                    // Keep the lock through a backoff so no worker hammers a failing exchange.
                    $this->apcu->holdUntil($k, $this->nowMs() + max(1000, $this->backoff(3)));
                }
            }
            return $entry;
        }
        // Nothing usable: a token is needed now.
        unset(self::$tokens[$k]);
        if (!$this->apcu->lock($k)) {
            $entry = $this->waitForShared($k);
            if ($entry !== null) {
                return $entry;
            }
            // The holder is slow or gone: exchange without the lock rather than fail.
            return $this->renewShared($k, null, false);
        }
        try {
            return $this->renewShared($k, null);
        } catch (KeylessError $e) {
            $this->apcu->unlock($k);
            throw $e;
        }
    }

    private function waitForShared($k)
    {
        $deadline = $this->nowMs() + $this->lockWaitMs;
        do {
            call_user_func($this->sleep, 25);
            $entry = $this->adoptShared($k, null);
            if ($entry !== null) {
                return $entry;
            }
        } while ($this->nowMs() < $deadline);
        return null;
    }

    /**
     * Reads the APCu entry, rebuilds its key and checks key and token belong
     * together. Returns an unexpired credential or null.
     */
    private function adoptShared($k, $local)
    {
        $v = $this->apcu->fetch($k);
        if ($v === null) {
            return null;
        }
        if (!isset($v['alg'], $v['pem'], $v['jkt'], $v['keyBornAt'], $v['accessToken'], $v['expiresAt'], $v['renewAt'])
            || $v['alg'] !== $this->algorithm || $this->nowMs() >= $v['expiresAt']) {
            return null;
        }
        if ($local !== null && $local['accessToken'] === $v['accessToken']) {
            return $local; // same credential, key already loaded
        }
        try {
            $key = ($local !== null && $local['jkt'] === $v['jkt'])
                ? $local['key'] : SenderKey::fromSharedMemory($v['alg'], $v['pem']);
        } catch (\Exception $e) {
            $key = null;
        }
        if ($key === null || $key->getThumbprint() !== $v['jkt'] || !$this->tokenBoundTo($v['accessToken'], $v['jkt'])) {
            $this->apcu->delete($k); // never use a token with a key it is not bound to
            return null;
        }
        $entry = array(
            'accessToken' => $v['accessToken'],
            'jkt' => $v['jkt'],
            'scope' => isset($v['scope']) ? $v['scope'] : null,
            'accountId' => isset($v['accountId']) ? $v['accountId'] : $this->accountId,
            'obtainedAt' => isset($v['obtainedAt']) ? $v['obtainedAt'] : 0,
            'expiresAt' => $v['expiresAt'],
            'renewAt' => $v['renewAt'],
            'keyBornAt' => $v['keyBornAt'],
            'nextAttemptAt' => 0,
            'failures' => 0,
            'key' => $key,
        );
        self::$tokens[$k] = $entry;
        return $entry;
    }

    /** cnf.jkt of a JWT access token must be $jkt; an opaque token is checked by the entry's jkt alone. */
    private function tokenBoundTo($accessToken, $jkt)
    {
        $claims = self::decodeJwtPayload($accessToken);
        if ($claims === null || !isset($claims['cnf']['jkt'])) {
            return true;
        }
        return $claims['cnf']['jkt'] === $jkt;
    }

    /** Exchanges with the current key (a new one when there is none or it is too old) and publishes key + token. */
    private function renewShared($k, $current, $holdsLock = true)
    {
        $t = $this->nowMs();
        if ($current !== null && $t - $current['keyBornAt'] < $this->maxKeyAgeMs) {
            $key = $current['key'];
            $bornAt = $current['keyBornAt'];
        } else {
            $key = new SenderKey($this->algorithm);
            $bornAt = $t;
        }
        $entry = $this->exchangeWithRetry($key);
        $entry['keyBornAt'] = $bornAt;
        $this->apcu->store($k, array(
            'alg' => $key->getAlg(),
            'pem' => $key->exportForSharedMemory(),
            'jkt' => $key->getThumbprint(),
            'keyBornAt' => $bornAt,
            'accessToken' => $entry['accessToken'],
            'scope' => $entry['scope'],
            'accountId' => $entry['accountId'],
            'obtainedAt' => $entry['obtainedAt'],
            'expiresAt' => $entry['expiresAt'],
            'renewAt' => $entry['renewAt'],
        ));
        if ($holdsLock) {
            $this->apcu->unlock($k);
        }
        $entry['key'] = $key;
        self::$tokens[$k] = $entry;
        return $entry;
    }

    // ---- process-statics path ---------------------------------------------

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

    private function loadShared($k, SenderKey $key)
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
        // The cache holds tokens only: one is usable only with the key it is bound to.
        if ($v['jkt'] !== $key->getThumbprint() || !$this->tokenBoundTo($v['accessToken'], $v['jkt'])) {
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
        // auth-service ExchangeError: {"error": <OAuth error>, "error_description": <generic text>};
        // 400 invalid_request / invalid_dpop_proof / invalid_scope / unsupported_grant_type,
        // 401 invalid_client, 503 temporarily_unavailable (retried with backoff).
        $oauthError = isset($body['error']) && is_string($body['error']) && preg_match('/^[a-z_]{1,64}$/', $body['error'])
            ? $body['error'] : 'exchange_error';
        $desc = isset($body['error_description']) && is_string($body['error_description'])
            ? substr($body['error_description'], 0, 200) : null;
        $err = new KeylessError("token exchange failed: $status $oauthError" . ($desc !== null ? ": $desc" : ''),
            $oauthError, $status, isset($body['rzp_code']) ? $body['rzp_code'] : null,
            $status === 429 || $status >= 500, $oauthError, $desc);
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
