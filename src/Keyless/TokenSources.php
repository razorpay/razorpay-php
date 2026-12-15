<?php

namespace Razorpay\Api\Keyless;

use Razorpay\Api\Errors\KeylessError;

/**
 * Workload identity token sources. Each resolves to a callable
 * (array $ctx) -> string returning the raw platform assertion (a JWT whose
 * audience is Razorpay's exchange). The assertion is a bearer secret for its
 * lifetime: it is never logged and never included in an error message.
 *
 * AWS (IAM outbound identity federation, STS GetWebIdentityToken) is the
 * supported path. This SDK does not depend on aws-sdk-php, so the STS call is
 * injected as the `awsGetWebIdentityToken` option. It receives the STS request
 * parameters and returns the token string or the STS result:
 *
 *   $sts = new \Aws\Sts\StsClient(['region' => getenv('AWS_REGION'), 'version' => 'latest']); // regional endpoint
 *   'awsGetWebIdentityToken' => function (array $params) use ($sts) {
 *       return $sts->getWebIdentityToken($params)['WebIdentityToken'];
 *   }
 *
 * $params is ['Audience' => ['https://auth.razorpay.com'], 'SigningAlgorithm' => 'RS256',
 * 'DurationSeconds' => 60, 'Tags' => [['Key' => 'rzp_jkt', 'Value' => <sender key thumbprint>]]].
 * The role needs sts:GetWebIdentityToken and sts:TagGetWebIdentityToken. CLI equivalent:
 *   aws sts get-web-identity-token --audience https://auth.razorpay.com \
 *     --signing-algorithm RS256 --duration-seconds 60 --tags Key=rzp_jkt,Value=<jkt>
 */
final class TokenSources
{
    const AUDIENCE = 'https://auth.razorpay.com';
    const AWS_JKT_TAG = 'rzp_jkt'; // [profile decision] tag key not yet fixed by the spec
    const AWS_DURATION_S = 60; // design: 60 s AWS token, used once
    const AWS_SIGNING_ALGORITHM = 'RS256';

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
        if (!is_callable($call)) {
            throw new \InvalidArgumentException(
                'aws token source needs awsGetWebIdentityToken: a callable that calls STS GetWebIdentityToken ' .
                '(aws-sdk-php StsClient::getWebIdentityToken) and returns WebIdentityToken; see README');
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
            } catch (\Throwable $e) {
                // Class name only: SDK exception messages can echo request details.
                throw new KeylessError('aws token source failed: ' . get_class($e), 'KEYLESS_TOKEN_SOURCE');
            }
            if ((is_array($out) || $out instanceof \ArrayAccess) && isset($out['WebIdentityToken'])) {
                $out = $out['WebIdentityToken'];
            }
            return self::checkAssertion($out, 'aws');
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
