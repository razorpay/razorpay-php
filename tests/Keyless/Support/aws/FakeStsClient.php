<?php
// Stand-in for aws/aws-sdk-php's Aws\Sts\StsClient, loaded only by
// AwsTokenSourceTest in a separate process (the real SDK is not a dependency).
// Mirrors the surface the SDK uses: constructor config, getApi()->hasOperation(),
// and the magic getWebIdentityToken(array) returning an array-accessible result.

namespace Aws\Sts;

class FakeApi
{
    public $ops;

    public function __construct(array $ops)
    {
        $this->ops = $ops;
    }

    public function hasOperation($name)
    {
        return in_array($name, $this->ops, true);
    }
}

class StsClient
{
    public static $configs = array();
    public static $calls = array();
    public static $ops = array('AssumeRole', 'GetWebIdentityToken');

    public function __construct(array $config)
    {
        self::$configs[] = $config;
    }

    public function getApi()
    {
        return new FakeApi(self::$ops);
    }

    public function __call($name, array $args)
    {
        self::$calls[] = array($name, $args[0]);
        return new \ArrayObject(array('WebIdentityToken' => 'aws.jwt.sig', 'Expiration' => '2026-12-15T00:01:00Z'));
    }
}
