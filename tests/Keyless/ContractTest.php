<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Errors\KeylessError;
use Razorpay\Api\Keyless\CredentialProvider;
use Razorpay\Api\Keyless\Dpop;
use Razorpay\Api\Keyless\Signer;

/**
 * Bodies copied from the servers:
 *  - auth-service app/Models/Keyless/ExchangeError.php (STATUS, DESCRIPTION, toResponseBody),
 *    app/Http/Controllers/KeylessTokenController.php (WWW-Authenticate on 401),
 *    app/Models/Keyless/ExchangeService.php (success body).
 *  - Edge kong-plugin-jwt-x dpop/response.lua (DESCRIPTIONS), dpop/constants.lua (reasons),
 *    dpop/access.lua (403 refusal, 503 bodies), http-signature-auth response.lua (error_body).
 */
class ContractTest extends TestCase
{
    const EDGE_WWW = 'DPoP algs="ES256 RS256"';

    /** auth-service ExchangeError: error => [status, error_description]. */
    const EXCHANGE_ERRORS = array(
        'invalid_request' => array(400, 'The request is missing a parameter or is malformed.'),
        'unsupported_grant_type' => array(400, 'The grant type is not supported.'),
        'invalid_client' => array(401, 'Client authentication failed.'),
        'invalid_dpop_proof' => array(400, 'The DPoP proof is invalid.'),
        'invalid_scope' => array(400, 'The requested scope is invalid.'),
        'temporarily_unavailable' => array(503, 'The service is temporarily unavailable. Retry later.'),
    );

    /** Edge jwt-x dpop/response.lua DESCRIPTIONS. */
    const EDGE_DESCRIPTIONS = array(
        'dpop_malformed' => 'The DPoP proof is missing or malformed',
        'dpop_invalid_signature' => 'The DPoP proof signature is invalid',
        'dpop_htm_htu_mismatch' => 'The DPoP proof does not match the request method or URL',
        'dpop_clock_skew' => 'The DPoP proof was created outside the allowed time window',
        'dpop_binding_mismatch' => 'The DPoP proof is not bound to this access token',
        'dpop_content_mismatch' => 'The DPoP proof does not match the request body or query',
        'dpop_replay' => 'The DPoP proof was already used',
        'scope_not_allowed' => 'This API is not available to a DPoP access token',
        'dpop_required' => 'This API needs a DPoP access token and proof',
        'identity_suspended' => 'The workload identity of this access token is not active',
        'ip_not_allowed' => 'The request does not come from an IP address allowed for this workload identity',
    );

    private $clock = 1765432100000;
    private $responses = array();
    private $exchanges = 0;

    protected function setUp(): void
    {
        CredentialProvider::resetProcessState();
    }

    private function provider(array $over = array())
    {
        return new CredentialProvider(array_merge(array(
            'clientId' => 'client_a',
            'mode' => 'test',
            'apcu' => false,
            'tokenSource' => function (array $ctx) {
                return 'aws.' . $ctx['jkt'] . '.sig';
            },
            'httpClient' => function ($m, $u, array $h, $b) {
                $this->exchanges++;
                $r = array_shift($this->responses);
                if ($r === 'ok') {
                    $jwk = json_decode(ApcuSharedCacheTest::b64d(explode('.', $h['DPoP'])[0]), true)['jwk'];
                    // ExchangeService success body
                    return array('status' => 200, 'headers' => array('cache-control' => 'no-store'), 'body' => json_encode(array(
                        'access_token' => CredentialProviderTest::jwt(array('cnf' => array('jkt' => Dpop::jwkThumbprint($jwk)), 'n' => $this->exchanges)),
                        'token_type' => 'DPoP',
                        'expires_in' => 900,
                        'scope' => 'orders_read',
                    )));
                }
                return $r;
            },
            'now' => function () {
                return $this->clock;
            },
            'sleep' => function ($ms) {
                $this->clock += $ms;
            },
            'random' => function () {
                return 0.0;
            },
        ), $over));
    }

    private static function exchangeErrorResponse($error)
    {
        list($status, $desc) = self::EXCHANGE_ERRORS[$error];
        $headers = array('cache-control' => 'no-store', 'pragma' => 'no-cache');
        if ($status === 401) {
            $headers['www-authenticate'] = 'DPoP error="' . $error . '", algs="RS256 ES256"';
        }
        return array('status' => $status, 'headers' => $headers,
            'body' => json_encode(array('error' => $error, 'error_description' => $desc)));
    }

    public function testExchangeSuccessBody()
    {
        $this->responses = array('ok');
        $c = $this->provider()->getCredential();
        $this->assertSame('orders_read', $c['scope']);
        $this->assertSame($this->clock + 900000 - 10000, $c['expiresAt']);
        $this->assertSame($this->clock + 600000, $c['renewAt']);
    }

    public function exchangeErrors()
    {
        $out = array();
        foreach (self::EXCHANGE_ERRORS as $error => $v) {
            $out[$error] = array($error, $v[0], $v[1]);
        }
        return $out;
    }

    /** @dataProvider exchangeErrors */
    public function testExchangeErrorBodies($error, $status, $desc)
    {
        $this->responses = array_fill(0, 3, self::exchangeErrorResponse($error));
        try {
            $this->provider()->getCredential();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame($error, $e->getCode());
            $this->assertSame($error, $e->getReason());
            $this->assertSame($desc, $e->getDescription());
            $this->assertSame($status, $e->getHttpStatusCode());
            $this->assertSame("token exchange failed: $status $error: $desc", $e->getMessage());
            $this->assertSame($status === 503, $e->isRetryable());
        }
        // Only temporarily_unavailable is retried (with backoff); 4xx is final.
        // invalid_dpop_proof is retried once only when the Date header moves the clock (none here).
        $this->assertSame($status === 503 ? 3 : 1, $this->exchanges);
    }

    public function testTemporarilyUnavailableKeepsTheCurrentToken()
    {
        $this->responses = array('ok');
        $p = $this->provider(array('maxAttempts' => 1));
        $first = $p->getCredential();
        $this->clock = $first['renewAt'] + 1;
        $this->responses = array(self::exchangeErrorResponse('temporarily_unavailable'));
        $this->assertSame($first['accessToken'], $p->getCredential()['accessToken']);
        $this->clock = $first['expiresAt'];
        $this->responses = array(self::exchangeErrorResponse('temporarily_unavailable'));
        $this->expectException(KeylessError::class);
        $p->getCredential();
    }

    /** Edge http-signature-auth error_body(reason, description). */
    private static function edgeBody($reason, $description)
    {
        return json_encode(array('error' => array(
            'code' => 'BAD_REQUEST_ERROR',
            'description' => $description,
            'source' => 'NA',
            'step' => 'NA',
            'reason' => $reason,
            'metadata' => new \stdClass(),
        )));
    }

    private static function response($status, $body, array $headers = array())
    {
        $r = new \WpOrg\Requests\Response();
        $r->status_code = $status;
        $r->body = $body;
        $r->headers = new \WpOrg\Requests\Response\Headers();
        foreach ($headers as $k => $v) {
            $r->headers[$k] = $v;
        }
        return $r;
    }

    public function edgeReasons()
    {
        $out = array();
        foreach (self::EDGE_DESCRIPTIONS as $reason => $desc) {
            $out[$reason] = array($reason, $desc, $reason === 'scope_not_allowed' ? 403 : 401);
        }
        return $out;
    }

    /** @dataProvider edgeReasons */
    public function testEdgeRefusalsBecomeKeylessErrorWithReason($reason, $desc, $status)
    {
        $err = Signer::gatewayError(self::response($status, self::edgeBody($reason, $desc), array('WWW-Authenticate' => self::EDGE_WWW)));
        $this->assertInstanceOf(KeylessError::class, $err);
        $this->assertSame($reason, $err->getReason());
        $this->assertSame('BAD_REQUEST_ERROR', $err->getCode());
        $this->assertSame($desc, $err->getDescription());
        $this->assertSame($status, $err->getHttpStatusCode());
        $this->assertFalse($err->isRetryable());
        $this->assertSame($reason === 'dpop_clock_skew', Signer::clockSkewRejected(
            self::response($status, self::edgeBody($reason, $desc))));
    }

    public function testEdge503Bodies()
    {
        // access.lua: replay store down on a write without Idempotency-Key, and client record unreadable
        foreach (array(
            'The service is temporarily unavailable. Retry with an Idempotency-Key header.',
            'The service is temporarily unavailable',
        ) as $desc) {
            $body = json_encode(array('error' => array('code' => 'SERVER_ERROR', 'description' => $desc)));
            $err = Signer::gatewayError(self::response(503, $body, array('WWW-Authenticate' => self::EDGE_WWW)));
            $this->assertInstanceOf(KeylessError::class, $err);
            $this->assertSame('SERVER_ERROR', $err->getCode());
            $this->assertSame('temporarily_unavailable', $err->getReason());
            $this->assertSame($desc, $err->getDescription());
            $this->assertTrue($err->isRetryable());
            // Not a DPoP answer: an ordinary API 503 keeps the usual ServerError path.
            $this->assertNull(Signer::gatewayError(self::response(503, $body)));
        }
    }

    public function testClockSkewMatchesTheReasonExactly()
    {
        $this->assertFalse(Signer::clockSkewRejected(self::response(401,
            self::edgeBody('dpop_replay', 'mentions dpop_clock_skew in text'))));
        $this->assertFalse(Signer::clockSkewRejected(self::response(401, '{"error":"dpop_clock_skew"}',
            array('WWW-Authenticate' => 'DPoP error="dpop_clock_skew"'))));
        $this->assertFalse(Signer::clockSkewRejected(self::response(403,
            self::edgeBody('dpop_clock_skew', self::EDGE_DESCRIPTIONS['dpop_clock_skew']))));
    }

    public function testOrdinaryApiErrorsAreNotKeylessErrors()
    {
        $body = json_encode(array('error' => array('code' => 'BAD_REQUEST_ERROR', 'description' => 'The amount must be at least INR 1.00',
            'source' => 'business', 'step' => 'payment_initiation', 'reason' => 'input_validation_failed', 'metadata' => new \stdClass())));
        $this->assertNull(Signer::gatewayError(self::response(400, $body)));
        $this->assertNull(Signer::gatewayError(self::response(401, json_encode(array('error' => array(
            'code' => 'BAD_REQUEST_ERROR', 'description' => 'Authentication failed'))))));
    }
}
