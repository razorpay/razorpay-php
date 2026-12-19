<?php

namespace Razorpay\Tests\Keyless\Support;

use Razorpay\Api\Keyless\Dpop;

/**
 * Test-only ES256 signer with the SenderKey shape. ES256 is not a proof
 * algorithm (decision D4): the SDK signs RS256 only, and these keys only build
 * the proofs every verifier must refuse (verdict cases c1_alg_es256_*). The key
 * is generated at run time and never stored.
 */
final class Es256TestKey
{
    private $key;
    private $publicJwk;

    public function __construct()
    {
        $this->key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
        $d = openssl_pkey_get_details($this->key);
        $this->publicJwk = Dpop::publicJwkFor(array(
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => Dpop::b64url(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => Dpop::b64url(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)),
        ));
    }

    public function getAlg()
    {
        return 'ES256';
    }

    public function getPublicJwk()
    {
        return $this->publicJwk;
    }

    public function getThumbprint()
    {
        return Dpop::jwkThumbprint($this->publicJwk);
    }

    /** JOSE raw R || S (64 bytes). */
    public function sign($input)
    {
        $der = '';
        openssl_sign((string) $input, $der, $this->key, OPENSSL_ALGO_SHA256);
        return self::derToRaw($der, 32);
    }

    private static function derToRaw($der, $size)
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $l = ord($der[$pos + 1]);
            $int = ltrim(substr($der, $pos + 2, $l), "\0");
            $pos += 2 + $l;
            $out .= str_pad($int, $size, "\0", STR_PAD_LEFT);
        }
        return $out;
    }
}
