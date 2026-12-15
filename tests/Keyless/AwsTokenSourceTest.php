<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Errors\KeylessError;
use Razorpay\Api\Keyless\TokenSources;

/**
 * source 'aws': aws/aws-sdk-php StsClient::getWebIdentityToken. The operation
 * and its parameters were checked against the STS model of aws/aws-sdk-php
 * 3.414.0 (src/data/sts/2011-06-15/api-2.json.php: GetWebIdentityToken, request
 * members Audience (list, 1-10), SigningAlgorithm, DurationSeconds (60-3600),
 * Tags (Key, Value); response WebIdentityToken, Expiration).
 */
class AwsTokenSourceTest extends TestCase
{
    const JKT = 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs';

    /** A mocked StsClient passed as awsStsClient. */
    private function stsMock(&$calls, array $ops = array('GetWebIdentityToken'))
    {
        $api = $this->getMockBuilder(\stdClass::class)->addMethods(array('hasOperation'))->getMock();
        $api->method('hasOperation')->willReturnCallback(function ($op) use ($ops) {
            return in_array($op, $ops, true);
        });
        $sts = $this->getMockBuilder(\stdClass::class)->addMethods(array('getApi', 'getWebIdentityToken'))->getMock();
        $sts->method('getApi')->willReturn($api);
        $sts->method('getWebIdentityToken')->willReturnCallback(function (array $params) use (&$calls) {
            $calls[] = $params;
            return new \ArrayObject(array('WebIdentityToken' => 'aws.jwt.sig'));
        });
        return $sts;
    }

    public function testBuiltInCallSendsExactStsParameters()
    {
        $calls = array();
        $src = TokenSources::resolve('aws', array('awsStsClient' => $this->stsMock($calls)));
        $this->assertSame('aws.jwt.sig', $src(array('jkt' => self::JKT)));
        $this->assertSame(array(array(
            'Audience' => array('https://auth.razorpay.com'),
            'SigningAlgorithm' => 'RS256',
            'DurationSeconds' => 60,
            'Tags' => array(array('Key' => 'rzp_jkt', 'Value' => self::JKT)),
        )), $calls);
    }

    public function testClearErrorWhenTheSdkHasNoGetWebIdentityToken()
    {
        $calls = array();
        $src = TokenSources::aws(array('awsStsClient' => $this->stsMock($calls, array('AssumeRole'))));
        try {
            $src(array('jkt' => self::JKT));
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('KEYLESS_TOKEN_SOURCE', $e->getCode());
            $this->assertStringContainsString('no STS GetWebIdentityToken', $e->getMessage());
            $this->assertStringContainsString('composer update aws/aws-sdk-php', $e->getMessage());
        }
        $this->assertSame(array(), $calls);
    }

    public function testClearErrorWhenTheSdkIsNotInstalled()
    {
        if (class_exists('\Aws\Sts\StsClient')) {
            $this->markTestSkipped('aws/aws-sdk-php is installed');
        }
        try {
            TokenSources::aws(array());
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('KEYLESS_TOKEN_SOURCE', $e->getCode());
            $this->assertStringContainsString('composer require aws/aws-sdk-php', $e->getMessage());
        }
    }

    public function testInjectedCallableStillWins()
    {
        $seen = null;
        $src = TokenSources::aws(array('awsGetWebIdentityToken' => function (array $p) use (&$seen) {
            $seen = $p;
            return 'aws.custom.sig';
        }));
        $this->assertSame('aws.custom.sig', $src(array('jkt' => self::JKT)));
        $this->assertSame(self::JKT, $seen['Tags'][0]['Value']);
    }

    public function testStsErrorsExposeOnlyClassAndAwsCode()
    {
        $src = TokenSources::aws(array('awsGetWebIdentityToken' => function () {
            throw new FakeAwsException('User: arn:aws:sts::123456789012:assumed-role/x is not authorized', 'AccessDenied');
        }));
        try {
            $src(array('jkt' => self::JKT));
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('aws token source failed: ' . FakeAwsException::class . ' (AccessDenied)', $e->getMessage());
            $this->assertSame('AccessDenied', $e->getReason());
            $this->assertStringNotContainsString('arn:aws', $e->getMessage());
        }
    }

    public function testRegionResolution()
    {
        $old = array(getenv('AWS_REGION'), getenv('AWS_DEFAULT_REGION'));
        putenv('AWS_REGION');
        putenv('AWS_DEFAULT_REGION');
        try {
            $this->assertNull(TokenSources::awsRegion(array()));
            putenv('AWS_DEFAULT_REGION=ap-southeast-1');
            $this->assertSame('ap-southeast-1', TokenSources::awsRegion(array()));
            putenv('AWS_REGION=ap-south-1');
            $this->assertSame('ap-south-1', TokenSources::awsRegion(array()));
            $this->assertSame('us-east-1', TokenSources::awsRegion(array('awsRegion' => 'us-east-1')));
        } finally {
            putenv($old[0] === false ? 'AWS_REGION' : 'AWS_REGION=' . $old[0]);
            putenv($old[1] === false ? 'AWS_DEFAULT_REGION' : 'AWS_DEFAULT_REGION=' . $old[1]);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBuildsARegionalStsClientLazily()
    {
        require __DIR__ . '/Support/aws/FakeStsClient.php';
        putenv('AWS_REGION=ap-south-1');
        $src = TokenSources::aws(array());
        $this->assertSame(array(), \Aws\Sts\StsClient::$configs, 'no client until the first call');
        $this->assertSame('aws.jwt.sig', $src(array('jkt' => self::JKT)));
        $src(array('jkt' => self::JKT));
        $this->assertSame(array(array('version' => 'latest', 'sts_regional_endpoints' => 'regional', 'region' => 'ap-south-1')),
            \Aws\Sts\StsClient::$configs, 'one client, regional endpoint');
        $this->assertSame('getWebIdentityToken', \Aws\Sts\StsClient::$calls[0][0]);
        $this->assertSame(array('https://auth.razorpay.com'), \Aws\Sts\StsClient::$calls[0][1]['Audience']);
    }
}

class FakeAwsException extends \RuntimeException
{
    private $awsCode;

    public function __construct($message, $awsCode)
    {
        parent::__construct($message);
        $this->awsCode = $awsCode;
    }

    public function getAwsErrorCode()
    {
        return $this->awsCode;
    }
}
