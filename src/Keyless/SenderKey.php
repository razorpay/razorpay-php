<?php

namespace Razorpay\Api\Keyless;

/**
 * In-memory DPoP sender key. The private half is an OpenSSL key handle; it
 * cannot be serialised or cloned, and var_dump / print_r / json_encode show
 * only the public thumbprint. Its one way out is exportForSharedMemory(), used
 * only by ApcuStore to share the key with the other PHP workers of the same
 * pool through APCu shared memory (never a file, never a log).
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
                "Unsupported sender key algorithm $alg; only " . implode(', ', Dpop::ALLOWED_ALGS) . ' is accepted');
        }
        if ($modulusBits < 2048) {
            throw new \InvalidArgumentException('RS256 sender keys must be at least 2048 bits');
        }
        $config = array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => (int) $modulusBits);
        $key = openssl_pkey_new($config);
        if ($key === false) {
            throw new \RuntimeException('could not generate a sender key (openssl)');
        }
        $this->init($key, $alg);
    }

    private function init($key, $alg)
    {
        $d = openssl_pkey_get_details($key);
        if ($alg !== 'RS256' || !isset($d['rsa']['n']) || $d['bits'] < 2048) {
            throw new \RuntimeException('sender key is not an RSA key of at least 2048 bits');
        }
        $jwk = array('kty' => 'RSA', 'n' => Dpop::b64url($d['rsa']['n']), 'e' => Dpop::b64url($d['rsa']['e']));
        unset($d); // the details array also holds the private parameters

        $this->privateKey = $key;
        $this->alg = $alg;
        $this->publicJwk = Dpop::publicJwkFor($jwk);
        $this->thumbprint = Dpop::jwkThumbprint($this->publicJwk);
    }

    /**
     * @internal ApcuStore only. The private key as an unencrypted PEM string, to
     * be kept in APCu shared memory next to the token bound to it. Never write it
     * to a file, a log, a PSR-16 cache or any other persistent store.
     */
    public function exportForSharedMemory()
    {
        $pem = '';
        if (!openssl_pkey_export($this->privateKey, $pem)) {
            throw new \RuntimeException('could not export the sender key (openssl)');
        }
        return $pem;
    }

    /** @internal ApcuStore only: rebuilds a key exported by exportForSharedMemory(). */
    public static function fromSharedMemory($alg, $pem)
    {
        if (!in_array($alg, Dpop::ALLOWED_ALGS, true) || !is_string($pem) || $pem === '') {
            throw new \InvalidArgumentException('bad shared sender key');
        }
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new \RuntimeException('could not load the shared sender key (openssl)');
        }
        $self = (new \ReflectionClass(__CLASS__))->newInstanceWithoutConstructor();
        $self->init($key, $alg);
        return $self;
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

    /** RSASSA-PKCS1-v1_5 / SHA-256 (RS256, the only proof algorithm). */
    public function sign($input)
    {
        $sig = '';
        if (!openssl_sign((string) $input, $sig, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('sender key signing failed');
        }
        return $sig;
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
