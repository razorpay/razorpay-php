<?php

namespace Razorpay\Api\Keyless;

use Razorpay\Api\Errors\KeylessError;

/**
 * Workload identity token sources. Each resolves to a callable
 * (array $ctx) -> string returning the raw platform assertion (a JWT whose
 * audience is Razorpay's exchange). The assertion is a bearer secret for its
 * lifetime: it is never logged and never included in an error message.
 *
 * AWS (IAM outbound identity federation, STS GetWebIdentityToken) is built in:
 * source 'aws' calls Aws\Sts\StsClient::getWebIdentityToken from aws/aws-sdk-php
 * (a suggested package, not a requirement: `composer require aws/aws-sdk-php`).
 * Parameters: Audience ['https://auth.razorpay.com'], SigningAlgorithm 'RS256',
 * DurationSeconds 60, Tags [['Key' => 'rzp_jkt', 'Value' => <sender key thumbprint>]],
 * on the regional STS endpoint (the API is not on the global one); region from the
 * awsRegion option, AWS_REGION or AWS_DEFAULT_REGION. The role needs
 * sts:GetWebIdentityToken and sts:TagGetWebIdentityToken.
 *
 * Overrides: awsStsClient (your own StsClient, e.g. custom credentials) or
 * awsGetWebIdentityToken (a callable doing the call; receives the parameters
 * above and returns the token string or the STS result). CLI equivalent:
 *   aws sts get-web-identity-token --audience https://auth.razorpay.com \
 *     --signing-algorithm RS256 --duration-seconds 60 --tags Key=rzp_jkt,Value=<jkt>
 */
final class TokenSources
{
    const AUDIENCE = 'https://auth.razorpay.com';
    const AWS_JKT_TAG = 'rzp_jkt'; // [profile decision] tag key not yet fixed by the spec
    const AWS_DURATION_S = 60; // design: 60 s AWS token, used once
    const AWS_SIGNING_ALGORITHM = 'RS256';
    const AWS_STS_CLASS = '\\Aws\\Sts\\StsClient';
    const AWS_OPERATION = 'GetWebIdentityToken';

    /** @return callable (array ['jkt' => string]) -> string */
    public static function resolve($source, array $options = array())
    {
        if (is_callable($source) && !is_string($source)) {
            return self::custom($source);
        }
        if ($source === 'aws') {
            return self::aws($options);
        }
        throw new \InvalidArgumentException(
            "source must be 'aws' or a callable returning the assertion");
    }

    public static function aws(array $options)
    {
        $call = isset($options['awsGetWebIdentityToken']) ? $options['awsGetWebIdentityToken'] : null;
        if ($call !== null && !is_callable($call)) {
            throw new \InvalidArgumentException('awsGetWebIdentityToken must be a callable returning WebIdentityToken');
        }
        if ($call === null) {
            $call = self::builtinAwsCall($options);
        }
        $audience = isset($options['audience']) ? $options['audience'] : self::AUDIENCE;
        $alg = isset($options['awsSigningAlgorithm']) ? $options['awsSigningAlgorithm'] : self::AWS_SIGNING_ALGORITHM;
        $duration = isset($options['awsDurationSeconds']) ? (int) $options['awsDurationSeconds'] : self::AWS_DURATION_S;

        return function (array $ctx = array()) use ($call, $audience, $alg, $duration) {
            if (empty($ctx['jkt'])) {
                throw new KeylessError('aws token source needs the sender key thumbprint', 'KEYLESS_TOKEN_SOURCE');
            }
            try {
                $out = call_user_func($call, array(
                    'Audience' => array($audience),
                    'SigningAlgorithm' => $alg,
                    'DurationSeconds' => $duration,
                    'Tags' => array(array('Key' => self::AWS_JKT_TAG, 'Value' => $ctx['jkt'])),
                ));
            } catch (KeylessError $e) {
                throw $e;
            } catch (\Throwable $e) {
                // Class name and AWS error code only: SDK exception messages can echo request details.
                $awsCode = method_exists($e, 'getAwsErrorCode') ? $e->getAwsErrorCode() : null;
                $awsCode = is_string($awsCode) && preg_match('/^[A-Za-z.]{1,64}$/', $awsCode) ? $awsCode : null;
                throw new KeylessError('aws token source failed: ' . get_class($e) . ($awsCode ? " ($awsCode)" : ''),
                    'KEYLESS_TOKEN_SOURCE', 401, null, false, $awsCode);
            }
            if ((is_array($out) || $out instanceof \ArrayAccess) && isset($out['WebIdentityToken'])) {
                $out = $out['WebIdentityToken'];
            }
            return self::checkAssertion($out, 'aws');
        };
    }

    /** Region for the regional STS endpoint: option, AWS_REGION, AWS_DEFAULT_REGION, else the AWS SDK's own resolution. */
    public static function awsRegion(array $options)
    {
        foreach (array(isset($options['awsRegion']) ? $options['awsRegion'] : null, getenv('AWS_REGION'), getenv('AWS_DEFAULT_REGION')) as $r) {
            if (is_string($r) && $r !== '') {
                return $r;
            }
        }
        return null;
    }

    /**
     * The default STS call: aws/aws-sdk-php StsClient::getWebIdentityToken.
     * The client is built on first use, so constructing Api costs nothing.
     */
    private static function builtinAwsCall(array $options)
    {
        $client = isset($options['awsStsClient']) ? $options['awsStsClient'] : null;
        if ($client === null && !class_exists(self::AWS_STS_CLASS)) {
            throw new KeylessError(
                "source 'aws' needs aws/aws-sdk-php: composer require aws/aws-sdk-php " .
                '(or pass awsGetWebIdentityToken / awsStsClient)', 'KEYLESS_TOKEN_SOURCE', 500);
        }
        if ($client !== null && !is_object($client)) {
            throw new \InvalidArgumentException('awsStsClient must be an Aws\\Sts\\StsClient');
        }
        $region = self::awsRegion($options);
        return function (array $params) use (&$client, $region) {
            if ($client === null) {
                $class = self::AWS_STS_CLASS;
                $cfg = array('version' => 'latest', 'sts_regional_endpoints' => 'regional');
                if ($region !== null) {
                    $cfg['region'] = $region;
                }
                $client = new $class($cfg);
            }
            // Older aws-sdk-php releases have no GetWebIdentityToken in their STS model.
            if (method_exists($client, 'getApi') && !$client->getApi()->hasOperation(self::AWS_OPERATION)) {
                throw new KeylessError('installed aws/aws-sdk-php has no STS GetWebIdentityToken: ' .
                    'upgrade it (composer update aws/aws-sdk-php)', 'KEYLESS_TOKEN_SOURCE', 500);
            }
            return $client->getWebIdentityToken($params);
        };
    }

    public static function custom(callable $fn)
    {
        return function (array $ctx = array()) use ($fn) {
            $jkt = isset($ctx['jkt']) ? $ctx['jkt'] : null;
            return self::checkAssertion(call_user_func($fn, array('audience' => self::AUDIENCE, 'jkt' => $jkt)), 'custom');
        };
    }

    public static function checkAssertion($value, $source)
    {
        if (!is_string($value) || $value === '' || preg_match('/\s/', $value)) {
            throw new KeylessError("$source token source returned no usable assertion", 'KEYLESS_TOKEN_SOURCE');
        }
        return $value;
    }
}
