<?php

namespace Razorpay\Api\Keyless;

/**
 * Razorpay DPoP proof profile (RFC 9449 + RFC 7638, with optional rzp_bh / rzp_qh).
 * Mirrors spec/dpop/reference.mjs; the shared vectors in tests/Keyless/fixtures/dpop
 * pin every byte of the output.
 */
final class Dpop
{
    // [profile decision] constants, one place each.
    const TYP = 'dpop+jwt';
    // RS256 is the only proof algorithm (decision D4): every verifier refuses any other alg.
    const ALLOWED_ALGS = array('RS256');
    const DEFAULT_ALG = 'RS256';
    const JTI_BYTES = 16;

    // Same bytes as JavaScript's JSON.stringify for these values.
    const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    public static function b64url($data)
    {
        return rtrim(strtr(base64_encode((string) $data), '+/', '-_'), '=');
    }

    /** base64url(SHA-256(bytes)) without padding. */
    public static function hashB64url($data)
    {
        return self::b64url(hash('sha256', $data === null ? '' : (string) $data, true));
    }

    public static function json($value)
    {
        $out = json_encode($value, self::JSON_FLAGS);
        if ($out === false) {
            throw new \InvalidArgumentException('value cannot be encoded as JSON');
        }
        return $out;
    }

    /** RFC 7638: required members in lexicographic order, no whitespace. */
    public static function thumbprintInput($jwk)
    {
        return self::json(self::publicJwkFor($jwk));
    }

    public static function jwkThumbprint($jwk)
    {
        return self::hashB64url(self::thumbprintInput($jwk));
    }

    /** Canonical public JWK for the proof header: thumbprint members only, in order. */
    public static function publicJwkFor($jwk)
    {
        $kty = is_array($jwk) && isset($jwk['kty']) ? $jwk['kty'] : null;
        if ($kty === 'EC') {
            foreach (array('crv', 'x', 'y') as $m) {
                if (!isset($jwk[$m]) || !is_string($jwk[$m])) {
                    throw new \InvalidArgumentException("EC JWK missing $m");
                }
            }
            return array('crv' => $jwk['crv'], 'kty' => 'EC', 'x' => $jwk['x'], 'y' => $jwk['y']);
        }
        if ($kty === 'RSA') {
            foreach (array('e', 'n') as $m) {
                if (!isset($jwk[$m]) || !is_string($jwk[$m])) {
                    throw new \InvalidArgumentException("RSA JWK missing $m");
                }
            }
            return array('e' => $jwk['e'], 'kty' => 'RSA', 'n' => $jwk['n']);
        }
        throw new \InvalidArgumentException('unsupported kty');
    }

    /**
     * Splits an absolute URL into raw parts without decoding or re-encoding.
     * query is null when there is no "?", "" when "?" is followed by nothing.
     */
    public static function splitUrl($url)
    {
        $re = '~^([A-Za-z][A-Za-z0-9+.-]*)://([^/?#]*)([^?#]*)(?:\?([^#]*))?(?:#.*)?$~s';
        if (!preg_match($re, (string) $url, $m, PREG_UNMATCHED_AS_NULL)) {
            throw new \InvalidArgumentException('not an absolute URL');
        }
        return array(
            'scheme' => $m[1],
            'host' => $m[2],
            'path' => $m[3],
            'query' => isset($m[4]) ? $m[4] : null,
        );
    }

    /** scheme (lower case) + "://" + host (lower case, default port dropped) + path as sent. */
    public static function normaliseHtu($scheme, $host, $path)
    {
        $s = strtolower($scheme);
        $h = strtolower($host);
        $defaultPort = $s === 'https' ? ':443' : ($s === 'http' ? ':80' : null);
        if ($defaultPort !== null && substr($h, -strlen($defaultPort)) === $defaultPort) {
            $h = substr($h, 0, -strlen($defaultPort));
        }
        $parts = preg_split('/[?#]/', (string) $path, 2);
        $p = $parts[0];
        if ($p === '') {
            $p = '/';
        }
        return $s . '://' . $h . $p;
    }

    public static function htuFromUrl($url)
    {
        $u = self::splitUrl($url);
        return self::normaliseHtu($u['scheme'], $u['host'], $u['path']);
    }

    public static function rawQuery($url)
    {
        $q = self::splitUrl($url)['query'];
        return $q === null ? '' : $q;
    }

    /** Fixed key order: typ, alg, jwk. */
    public static function proofHeader($alg, $jwk)
    {
        return array('typ' => self::TYP, 'alg' => $alg, 'jwk' => self::publicJwkFor($jwk));
    }

    /** Fixed key order: htm, htu, iat, jti, ath, rzp_bh, rzp_qh. Absent (null) claims omitted. */
    public static function proofClaims(array $c)
    {
        $out = array(
            'htm' => isset($c['htm']) ? $c['htm'] : null,
            'htu' => isset($c['htu']) ? $c['htu'] : null,
            'iat' => isset($c['iat']) ? $c['iat'] : null,
            'jti' => isset($c['jti']) ? $c['jti'] : null,
        );
        foreach (array('ath', 'rzp_bh', 'rzp_qh') as $k) {
            if (isset($c[$k])) {
                $out[$k] = $c[$k];
            }
        }
        return $out;
    }

    public static function signingInput(array $header, array $claims)
    {
        return self::b64url(self::json($header)) . '.' . self::b64url(self::json($claims));
    }

    public static function newJti()
    {
        return self::b64url(random_bytes(self::JTI_BYTES));
    }

    /**
     * Builds a proof JWS.
     *  key            SenderKey
     *  method         HTTP method
     *  url            absolute URL exactly as sent (query and fragment are cut from htu)
     *  iat            Unix seconds (already clock-corrected)
     *  accessToken    present => resource request: ath is added
     *  contentHashes  resource requests only: also add rzp_bh / rzp_qh (off by default, slice decision D2)
     *  body           raw body bytes as sent
     */
    public static function createProof(array $o)
    {
        /** @var SenderKey $key */
        $key = $o['key'];
        $claims = array(
            'htm' => strtoupper((string) $o['method']),
            'htu' => self::htuFromUrl($o['url']),
            'iat' => (int) $o['iat'],
            'jti' => isset($o['jti']) ? $o['jti'] : self::newJti(),
        );
        $accessToken = isset($o['accessToken']) ? $o['accessToken'] : null;
        if ($accessToken !== null) {
            $claims['ath'] = self::hashB64url($accessToken);
            if (!empty($o['contentHashes'])) {
                $claims['rzp_bh'] = self::hashB64url(isset($o['body']) ? $o['body'] : '');
                $claims['rzp_qh'] = self::hashB64url(self::rawQuery($o['url']));
            }
        }
        $input = self::signingInput(self::proofHeader($key->getAlg(), $key->getPublicJwk()), self::proofClaims($claims));
        return $input . '.' . self::b64url($key->sign($input));
    }
}
