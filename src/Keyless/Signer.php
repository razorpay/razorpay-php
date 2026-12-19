<?php

namespace Razorpay\Api\Keyless;

use Razorpay\Api\Errors\KeylessError;

/**
 * Signs an API request with the temporary credential and a fresh DPoP proof.
 *
 * The final URL (with the query Requests would append) and the final body bytes
 * are fixed here and handed to Requests as-is, so htu (and rzp_qh / rzp_bh when
 * contentHashes is on) match what goes on the wire.
 */
final class Signer
{
    const CLOCK_SKEW_REASON = 'dpop_clock_skew';

    /**
     * Same encoding Requests uses: GET / HEAD / DELETE put data in the query,
     * other methods send a string as-is or a form-encoded array.
     *
     * @return array [string $url, string|array $body, string $bodyBytes]
     */
    public static function prepare($method, $url, $data)
    {
        $method = strtoupper($method);
        if (in_array($method, array('GET', 'HEAD', 'DELETE'), true)) {
            if (!empty($data)) {
                $query = is_array($data) ? http_build_query($data, '', '&') : (string) $data;
                $url = self::appendQuery($url, $query);
            }
            return array($url, '', '');
        }
        if ($data === null || $data === array() || $data === '') {
            return array($url, '', '');
        }
        if (is_string($data)) {
            return array($url, $data, $data);
        }
        foreach ($data as $v) {
            if ($v instanceof \CURLFile) {
                // multipart: curl builds the body (and boundary) itself
                return array($url, $data, null);
            }
        }
        $body = http_build_query($data, '', '&');
        return array($url, $body, $body);
    }

    private static function appendQuery($url, $query)
    {
        if ($query === '') {
            return $url;
        }
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $url = substr($url, 0, $hash);
        }
        $parts = parse_url($url);
        if (empty($parts['query'])) {
            return rtrim($url, '?') . '?' . $query;
        }
        return $url . '&' . $query;
    }

    /**
     * Reasons the gateway puts in error.reason of a DPoP refusal (Edge jwt-x
     * dpop/constants.lua and dpop/response.lua). 401 unless noted.
     */
    const GATEWAY_REASONS = array(
        'dpop_malformed', 'dpop_invalid_signature', 'dpop_htm_htu_mismatch', 'dpop_clock_skew',
        'dpop_binding_mismatch', 'dpop_content_mismatch', 'dpop_replay', 'dpop_required',
        'identity_suspended', 'ip_not_allowed',
        'scope_not_allowed', // 403
    );

    /** @return array|null error object of a Razorpay error body ({"error": {...}}) */
    private static function errorObject($response)
    {
        $b = json_decode((string) $response->body, true);
        return is_array($b) && isset($b['error']) && is_array($b['error']) ? $b['error'] : null;
    }

    private static function responseHeader($response, $name)
    {
        return isset($response->headers[$name]) ? (string) $response->headers[$name] : '';
    }

    /** 401 whose error.reason is exactly dpop_clock_skew (never a substring match). */
    public static function clockSkewRejected($response)
    {
        if (!$response || (int) $response->status_code !== 401) {
            return false;
        }
        $e = self::errorObject($response);
        return $e !== null && isset($e['reason']) && $e['reason'] === self::CLOCK_SKEW_REASON;
    }

    /**
     * Maps a DPoP refusal by the gateway to a KeylessError; null for anything
     * else (ordinary API errors keep their usual exception classes).
     *  - 401 / 403 with a DPoP reason in error.reason.
     *  - 5xx answered by the DPoP check itself (WWW-Authenticate: DPoP ...), e.g.
     *    503 when the replay store is down (every write is refused, Idempotency-Key
     *    or not) or the client record is unreadable. Retryable, but never retried
     *    here: the write was not executed; the caller decides when to repeat it.
     *
     * @return KeylessError|null
     */
    public static function gatewayError($response)
    {
        if (!$response) {
            return null;
        }
        $status = (int) $response->status_code;
        $e = self::errorObject($response);
        if ($e === null) {
            return null;
        }
        $code = isset($e['code']) && is_string($e['code']) ? $e['code'] : 'KEYLESS_ERROR';
        $desc = isset($e['description']) && is_string($e['description']) ? $e['description'] : null;
        $reason = isset($e['reason']) && is_string($e['reason']) ? $e['reason'] : null;
        if (($status === 401 || $status === 403) && in_array($reason, self::GATEWAY_REASONS, true)) {
            return new KeylessError("keyless request refused: $status $reason" . ($desc !== null ? ": $desc" : ''),
                $code, $status, null, false, $reason, $desc);
        }
        $dpop = stripos(self::responseHeader($response, 'www-authenticate'), 'DPoP') === 0;
        if ($status >= 500 && $dpop) {
            return new KeylessError("keyless request failed: $status $code" . ($desc !== null ? ": $desc" : ''),
                $code, $status, null, $status === 503, $status === 503 ? 'temporarily_unavailable' : 'server_error', $desc);
        }
        return null;
    }

    /**
     * Sends with Authorization: DPoP <token> and a DPoP proof (with ath).
     * One retry, for every method, when the API rejects the proof as stale
     * (401 dpop_clock_skew, rejected before any processing) and the Date header
     * moves the clock. Nothing else is retried, so a write is never replayed.
     * A DPoP refusal by the gateway throws KeylessError (gatewayError()); on
     * dpop_binding_mismatch the credential is dropped first.
     */
    public static function send(CredentialProvider $provider, $method, $url, $data, array $headers, array $options)
    {
        list($finalUrl, $body, $bodyBytes) = self::prepare($method, $url, $data);
        if ($bodyBytes === null && $provider->contentHashes()) {
            throw new KeylessError('contentHashes cannot hash a multipart upload body', 'KEYLESS_UNSUPPORTED_BODY', 400);
        }
        foreach (array_keys($headers) as $h) {
            if (strtolower($h) === 'authorization' || strtolower($h) === 'dpop') {
                unset($headers[$h]);
            }
        }
        // A redirect would carry the credential to a URL the proof does not name.
        $options['follow_redirects'] = false;
        $options['data_format'] = 'body';
        unset($options['auth']);

        $requests = class_exists('\WpOrg\Requests\Requests') ? '\WpOrg\Requests\Requests' : '\Requests';
        $last = null;
        $attempt = function () use (&$last, $provider, $method, $finalUrl, $body, $bodyBytes, $headers, $options, $requests) {
            $cred = $provider->getCredential();
            $last = $cred;
            $headers['Authorization'] = 'DPoP ' . $cred['accessToken'];
            $headers['DPoP'] = Dpop::createProof(array(
                'key' => $cred['key'],
                'method' => $method,
                'url' => $finalUrl,
                'iat' => $provider->nowSeconds(),
                'accessToken' => $cred['accessToken'],
                'body' => $bodyBytes,
                'contentHashes' => $provider->contentHashes(),
            ));
            return $requests::request($finalUrl, $headers, $body, $method, $options);
        };

        $response = $attempt();
        if (self::clockSkewRejected($response)) {
            $date = isset($response->headers['date']) ? $response->headers['date'] : null;
            if ($provider->adjustClock($date)) {
                $response = $attempt();
            }
        }
        $err = self::gatewayError($response);
        if ($err !== null) {
            if ($err->getReason() === 'dpop_binding_mismatch') {
                // The token and the key no longer belong together: never send this pair again.
                $provider->invalidate($last['accessToken']);
            }
            throw $err;
        }
        return $response;
    }
}
