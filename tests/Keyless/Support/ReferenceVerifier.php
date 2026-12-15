<?php

namespace Razorpay\Tests\Keyless\Support;

use Razorpay\Api\Keyless\Dpop;

/**
 * PHP port of verifyProof() in fixtures/dpop/reference.mjs (profile section 3),
 * used to check that proofs signed by the SDK pass the profile's verifier and
 * that each verdict case fails the expected check. Test code only.
 */
final class ReferenceVerifier
{
    const CLOCK_SKEW_S = 60;
    const JTI_TTL_S = 120;
    const WRITE_METHODS = array('POST', 'PUT', 'PATCH', 'DELETE');
    const RSA_MIN_BITS = 2048;
    const PRIVATE_MEMBERS = array('d', 'p', 'q', 'dp', 'dq', 'qi', 'oth', 'k');
    const REASONS = array(
        1 => 'dpop_malformed',
        2 => 'dpop_invalid_signature',
        3 => 'dpop_htm_htu_mismatch',
        4 => 'dpop_clock_skew',
        5 => 'dpop_binding_mismatch',
        6 => 'dpop_content_mismatch',
        7 => 'dpop_replay',
    );

    private static function fail($check)
    {
        return array('ok' => false, 'check' => $check, 'reason' => self::REASONS[$check]);
    }

    public static function b64urlDecodeStrict($s)
    {
        if (!is_string($s) || !preg_match('/^[A-Za-z0-9_-]*$/', $s) || strlen($s) % 4 === 1) {
            return null;
        }
        $r = base64_decode(strtr($s, '-_', '+/'), true);
        return $r === false ? null : $r;
    }

    private static function parseJsonObject($bytes)
    {
        $v = json_decode($bytes);
        return $v instanceof \stdClass ? $v : null; // objects only, not arrays / scalars
    }

    private static function isB64urlOf($s, $len, $bytes)
    {
        if (!is_string($s) || strlen($s) !== $len) {
            return false;
        }
        $d = self::b64urlDecodeStrict($s);
        return $d !== null && strlen($d) === $bytes;
    }

    // ---- DER helpers to turn a public JWK into a PEM openssl can load ----

    private static function derLen($n)
    {
        if ($n < 0x80) {
            return chr($n);
        }
        $b = '';
        while ($n > 0) {
            $b = chr($n & 0xff) . $b;
            $n >>= 8;
        }
        return chr(0x80 | strlen($b)) . $b;
    }

    private static function der($tag, $body)
    {
        return chr($tag) . self::derLen(strlen($body)) . $body;
    }

    private static function derInt($bytes)
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0" . $bytes;
        }
        return self::der(0x02, $bytes);
    }

    private static function pem($spki)
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function rawToDer($raw)
    {
        return self::der(0x30, self::derInt(substr($raw, 0, 32)) . self::derInt(substr($raw, 32)));
    }

    /** Returns an OpenSSL public key if $jwk is a public key that matches $alg, else null. */
    private static function importJwkFor($alg, $jwk)
    {
        if (!($jwk instanceof \stdClass)) {
            return null;
        }
        foreach (self::PRIVATE_MEMBERS as $m) {
            if (property_exists($jwk, $m)) {
                return null;
            }
        }
        $kty = isset($jwk->kty) ? $jwk->kty : null;
        if ($alg === 'ES256') {
            if ($kty !== 'EC' || !isset($jwk->crv) || $jwk->crv !== 'P-256') {
                return null;
            }
            $x = self::b64urlDecodeStrict(isset($jwk->x) ? $jwk->x : null);
            $y = self::b64urlDecodeStrict(isset($jwk->y) ? $jwk->y : null);
            if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
                return null;
            }
            $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        } elseif ($alg === 'RS256') {
            if ($kty !== 'RSA' || !isset($jwk->e) || $jwk->e !== 'AQAB') {
                return null;
            }
            $n = self::b64urlDecodeStrict(isset($jwk->n) ? $jwk->n : null);
            if ($n === null || $n === '' || ord($n[0]) === 0 || strlen($n) * 8 < self::RSA_MIN_BITS) {
                return null;
            }
            $rsaPub = self::der(0x30, self::derInt($n) . self::derInt("\x01\x00\x01"));
            $algId = hex2bin('300d06092a864886f70d0101010500');
            $spki = self::der(0x30, $algId . self::der(0x03, "\0" . $rsaPub));
        } else {
            return null;
        }
        $key = openssl_pkey_get_public(self::pem($spki));
        return $key === false ? null : $key;
    }

    /**
     * request: ['method', 'url', 'body']; proof: string, array (header repeated) or null.
     * opts: now, seenJtis (by reference, array), accessToken, cnfJkt, clientId, contentHashes (default false).
     */
    public static function verify(array $request, $proof, array $opts, array &$seenJtis)
    {
        $now = $opts['now'];
        if (is_array($proof)) {
            if (count($proof) !== 1) {
                return self::fail(1);
            }
            $proof = $proof[0];
        }
        if (!is_string($proof)) {
            return self::fail(1);
        }
        $parts = explode('.', $proof);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '') {
            return self::fail(1);
        }
        $hb = self::b64urlDecodeStrict($parts[0]);
        $pb = self::b64urlDecodeStrict($parts[1]);
        $sig = self::b64urlDecodeStrict($parts[2]);
        if ($hb === null || $pb === null || $sig === null) {
            return self::fail(1);
        }
        $header = self::parseJsonObject($hb);
        $claims = self::parseJsonObject($pb);
        if (!$header || !$claims) {
            return self::fail(1);
        }
        if (!isset($header->typ) || $header->typ !== Dpop::TYP) {
            return self::fail(1);
        }
        if (!isset($header->alg) || !in_array($header->alg, Dpop::ALLOWED_ALGS, true)) {
            return self::fail(1);
        }
        $key = self::importJwkFor($header->alg, isset($header->jwk) ? $header->jwk : null);
        if (!$key) {
            return self::fail(1);
        }
        if (!isset($claims->htm, $claims->htu) || !is_string($claims->htm) || !is_string($claims->htu)) {
            return self::fail(1);
        }
        if (!isset($claims->iat) || !is_int($claims->iat)) {
            return self::fail(1);
        }
        if (!self::isB64urlOf(isset($claims->jti) ? $claims->jti : null, 22, 16)) {
            return self::fail(1);
        }
        foreach (array('ath', 'rzp_bh', 'rzp_qh') as $c) {
            if (property_exists($claims, $c) && !is_string($claims->$c)) {
                return self::fail(1);
            }
        }

        // 2. signature over the bytes as received
        $input = $parts[0] . '.' . $parts[1];
        if ($header->alg === 'ES256') {
            $ok = strlen($sig) === 64 && openssl_verify($input, self::rawToDer($sig), $key, OPENSSL_ALGO_SHA256) === 1;
        } else {
            $ok = openssl_verify($input, $sig, $key, OPENSSL_ALGO_SHA256) === 1;
        }
        if (!$ok) {
            return self::fail(2);
        }

        // 3. htm / htu
        if ($claims->htm !== $request['method']) {
            return self::fail(3);
        }
        try {
            $htu = Dpop::htuFromUrl($request['url']);
        } catch (\InvalidArgumentException $e) {
            return self::fail(3);
        }
        if ($claims->htu !== $htu) {
            return self::fail(3);
        }

        // 4. iat window, inclusive
        if (abs($claims->iat - $now) > self::CLOCK_SKEW_S) {
            return self::fail(4);
        }

        // 5. token binding (resource requests only)
        $jkt = Dpop::jwkThumbprint(json_decode(json_encode($header->jwk), true));
        $accessToken = isset($opts['accessToken']) ? $opts['accessToken'] : null;
        $resource = $accessToken !== null;
        if ($resource) {
            $ath = isset($claims->ath) ? $claims->ath : null;
            if (!is_string($ath) || !hash_equals(Dpop::hashB64url($accessToken), $ath)) {
                return self::fail(5);
            }
            $cnf = isset($opts['cnfJkt']) ? $opts['cnfJkt'] : null;
            if (!is_string($cnf) || !hash_equals($cnf, $jkt)) {
                return self::fail(5);
            }
        }

        // 6. content hashes, only when the option is on (profile D2, default off)
        if (!empty($opts['contentHashes'])) {
            $qh = Dpop::hashB64url(Dpop::rawQuery($request['url']));
            $bh = Dpop::hashB64url(isset($request['body']) ? $request['body'] : '');
            if ($resource || property_exists($claims, 'rzp_qh')) {
                if (!isset($claims->rzp_qh) || !hash_equals($qh, $claims->rzp_qh)) {
                    return self::fail(6);
                }
            }
            if ($resource || property_exists($claims, 'rzp_bh')) {
                if (!isset($claims->rzp_bh) || !hash_equals($bh, $claims->rzp_bh)) {
                    return self::fail(6);
                }
            }
        }

        // 7. replay (writes only); record only after every check passed
        if (in_array($request['method'], self::WRITE_METHODS, true)) {
            $k = (isset($opts['clientId']) ? $opts['clientId'] : $jkt) . '|' . $claims->jti;
            foreach ($seenJtis as $kk => $t) {
                if ($now - $t > self::JTI_TTL_S) {
                    unset($seenJtis[$kk]);
                }
            }
            if (isset($seenJtis[$k])) {
                return self::fail(7);
            }
            $seenJtis[$k] = $now;
        }
        return array('ok' => true);
    }
}
