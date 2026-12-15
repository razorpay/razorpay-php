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

    public static function clockSkewRejected($response)
    {
        if (!$response || (int) $response->status_code !== 401) {
            return false;
        }
        $www = isset($response->headers['www-authenticate']) ? (string) $response->headers['www-authenticate'] : '';
        return strpos($www, self::CLOCK_SKEW_REASON) !== false
            || strpos((string) $response->body, self::CLOCK_SKEW_REASON) !== false;
    }

    /**
     * Sends with Authorization: DPoP <token> and a DPoP proof (with ath).
     * One retry, for every method, when the API rejects the proof as stale
     * (401 dpop_clock_skew, rejected before any processing) and the Date header
     * moves the clock. Nothing else is retried, so a write is never replayed.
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
        $attempt = function () use ($provider, $method, $finalUrl, $body, $bodyBytes, $headers, $options, $requests) {
            $cred = $provider->getCredential();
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
        return $response;
    }
}
