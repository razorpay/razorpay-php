<?php

namespace Razorpay\Api\Keyless;

/**
 * In-memory DPoP sender key. The private half never leaves this object: it is
 * an OpenSSL key handle (no PEM string is ever exported), it cannot be
 * serialised or cloned, and var_dump / print_r / json_encode show only the
 * public thumbprint.
 */
final class SenderKey implements \JsonSerializable
{
    private $alg;
    private $publicJwk;
    private $thumbprint;
    private $privateKey;

    public function __construct($alg = Dpop::DEFAULT_ALG, $modulusBits = 2048)
    {
        if (!in_array($alg, Dpop::ALLOWED_ALGS, true)) {
            throw new \InvalidArgumentException(
                "Unsupported sender key algorithm $alg; use one of " . implode(', ', Dpop::ALLOWED_ALGS));
        }
        if ($alg === 'RS256' && $modulusBits < 2048) {
            throw new \InvalidArgumentException('RS256 sender keys must be at least 2048 bits');
        }
        $config = $alg === 'ES256'
            ? array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1')
            : array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => (int) $modulusBits);
        $key = openssl_pkey_new($config);
        if ($key === false) {
            throw new \RuntimeException('could not generate a sender key (openssl)');
        }
        $d = openssl_pkey_get_details($key);
        if ($alg === 'ES256') {
            $jwk = array(
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => Dpop::b64url(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                'y' => Dpop::b64url(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            );
        } else {
            $jwk = array('kty' => 'RSA', 'n' => Dpop::b64url($d['rsa']['n']), 'e' => Dpop::b64url($d['rsa']['e']));
        }
        unset($d); // the details array also holds the private parameters

        $this->privateKey = $key;
        $this->alg = $alg;
        $this->publicJwk = Dpop::publicJwkFor($jwk);
        $this->thumbprint = Dpop::jwkThumbprint($this->publicJwk);
    }

    public function getAlg()
    {
        return $this->alg;
    }

    public function getPublicJwk()
    {
        return $this->publicJwk;
    }

    public function getThumbprint()
    {
        return $this->thumbprint;
    }

    /** ES256: raw R || S (64 bytes). RS256: RSASSA-PKCS1-v1_5 / SHA-256. */
    public function sign($input)
    {
        $sig = '';
        if (!openssl_sign((string) $input, $sig, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('sender key signing failed');
        }
        return $this->alg === 'ES256' ? self::derToRaw($sig, 32) : $sig;
    }

    /** ECDSA DER SEQUENCE { INTEGER r, INTEGER s } -> fixed-width r || s. */
    public static function derToRaw($der, $size)
    {
        $pos = 0;
        $len = strlen($der);
        $readLen = function () use ($der, &$pos) {
            $l = ord($der[$pos++]);
            if ($l & 0x80) {
                $n = $l & 0x7f;
                $l = 0;
                for ($i = 0; $i < $n; $i++) {
                    $l = ($l << 8) | ord($der[$pos++]);
                }
            }
            return $l;
        };
        if ($len < 8 || ord($der[$pos++]) !== 0x30) {
            throw new \RuntimeException('bad ECDSA signature');
        }
        $readLen();
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$pos++]) !== 0x02) {
                throw new \RuntimeException('bad ECDSA signature');
            }
            $l = $readLen();
            $int = ltrim(substr($der, $pos, $l), "\0");
            $pos += $l;
            if (strlen($int) > $size) {
                throw new \RuntimeException('bad ECDSA signature');
            }
            $out .= str_pad($int, $size, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    public function __debugInfo()
    {
        return array('alg' => $this->alg, 'jkt' => $this->thumbprint);
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return array('alg' => $this->alg, 'jkt' => $this->thumbprint);
    }

    public function __sleep()
    {
        throw new \LogicException('SenderKey cannot be serialised');
    }

    public function __serialize(): array
    {
        throw new \LogicException('SenderKey cannot be serialised');
    }

    public function __clone()
    {
        throw new \LogicException('SenderKey cannot be cloned');
    }
}
