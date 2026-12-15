<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Errors\KeylessError;
use Razorpay\Api\Keyless\CredentialProvider;
use Razorpay\Api\Keyless\Dpop;
use Razorpay\Api\Keyless\TokenSources;
use Razorpay\Tests\Keyless\Support\ReferenceVerifier;

class ArrayCache
{
    public $data = array();
    public $ttls = array();

    public function get($key, $default = null)
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->data[$key] = $value;
        $this->ttls[$key] = $ttl;
        return true;
    }
}

class CredentialProviderTest extends TestCase
{
    const START_MS = 1765432100000;

    private $clock;
    private $calls;
    private $queue;
    private $assertions;

    protected function setUp(): void
    {
        CredentialProvider::resetProcessState();
        $this->clock = self::START_MS;
        $this->calls = array();
        $this->queue = array();
        $this->assertions = array();
    }

    public static function jwt(array $claims)
    {
        return Dpop::b64url('{"alg":"none"}') . '.' . Dpop::b64url(json_encode($claims)) . '.sig';
    }

    /** In-memory exchange: verifies the proof like the server would and mints a bound token. */
    private function exchange()
    {
        return function ($method, $url, array $headers, $body) {
            parse_str($body, $form);
            $proof = $headers['DPoP'];
            $seen = array();
            $verdict = ReferenceVerifier::verify(array('method' => $method, 'url' => $url, 'body' => $body), $proof,
                array('now' => intdiv($this->clock, 1000)), $seen);
            $jwk = json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $proof)[0]), true)['jwk'];
            $this->calls[] = array('form' => $form, 'verdict' => $verdict, 'jkt' => Dpop::jwkThumbprint($jwk), 'proof' => $proof);
            if ($this->queue) {
                $r = array_shift($this->queue);
                if ($r instanceof \Exception) {
                    throw $r;
                }
                if ($r !== 'ok') {
                    return $r;
                }
            }
            $n = count($this->calls);
            return array('status' => 200, 'headers' => array(), 'body' => json_encode(array(
                'access_token' => self::jwt(array('cnf' => array('jkt' => Dpop::jwkThumbprint($jwk)), 'client_id' => $form['client_id'], 'mode' => $form['mode'], 'n' => $n)),
                'token_type' => 'DPoP',
                'expires_in' => 900,
                'scope' => isset($form['scope']) ? $form['scope'] : '',
            )));
        };
    }

    private function provider(array $over = array())
    {
        return new CredentialProvider(array_merge(array(
            'clientId' => 'client_a',
            'mode' => 'test',
            'scopes' => array('orders_read'),
            'apcu' => false, // process-memory path; ApcuStoreTest covers APCu
            'tokenSource' => TokenSources::aws(array('awsGetWebIdentityToken' => function (array $p) {
                $this->assertions[] = $p;
                return array('WebIdentityToken' => 'aws.' . Dpop::b64url($p['Tags'][0]['Value']) . '.sig');
            })),
            'httpClient' => $this->exchange(),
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

    public function testExchangeRequestShapeAndAwsParams()
    {
        $p = $this->provider(array('accountId' => 'acc_Abc123', 'scopes' => 'orders_read  orders_create orders_read'));
        $c = $p->getCredential();
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame(array('ok' => true), $call['verdict']);
        $this->assertSame(array(
            'grant_type' => 'client_credentials',
            'client_id' => 'client_a',
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => 'aws.' . Dpop::b64url($c['key']->getThumbprint()) . '.sig',
            'mode' => 'test',
            'scope' => 'orders_create orders_read',
            'account_id' => 'acc_Abc123',
        ), $call['form']);
        $claims = json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $call['proof'])[1]), true);
        $this->assertArrayNotHasKey('ath', $claims);
        $this->assertSame('RS256', json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $call['proof'])[0]), true)['alg']);
        $this->assertSame(array(
            'Audience' => array('https://auth.razorpay.com'),
            'SigningAlgorithm' => 'RS256',
            'DurationSeconds' => 60,
            'Tags' => array(array('Key' => 'rzp_jkt', 'Value' => $c['key']->getThumbprint())),
        ), $this->assertions[0]);
        $this->assertSame($c['key']->getThumbprint(), $call['jkt']);
    }

    public function testOnlyRs256IsAccepted()
    {
        $c = $this->provider(array('algorithm' => 'RS256'))->getCredential();
        $this->assertSame('RS256', $c['key']->getAlg());
        $this->assertSame(array('ok' => true), $this->calls[0]['verdict']);
        foreach (array('ES256', 'HS256', 'none') as $alg) {
            try {
                $this->provider(array('algorithm' => $alg));
                $this->fail("$alg accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('RS256', $e->getMessage());
            }
        }
    }

    public function testCacheIsolationPerClientModeMerchantScopes()
    {
        $this->provider()->getCredential();
        $this->provider()->getCredential(); // same config, new instance: process cache hit
        $this->assertCount(1, $this->calls);

        $tokens = array();
        foreach (array(
            array('clientId' => 'client_b'),
            array('mode' => 'live'),
            array('accountId' => 'acc_One'),
            array('accountId' => 'acc_Two'),
            array('scopes' => array('orders_create')),
        ) as $i => $over) {
            $tokens[] = $this->provider($over)->getCredential()['accessToken'];
            $this->assertCount($i + 2, $this->calls, json_encode($over));
        }
        $this->assertCount(count($tokens), array_unique($tokens));
        // ... and each is reused for its own key
        $this->provider(array('accountId' => 'acc_One'))->getCredential();
        $this->assertCount(6, $this->calls);
    }

    public function testNewProcessNewKeyNewExchange()
    {
        $a = $this->provider()->getCredential();
        CredentialProvider::resetProcessState();
        $b = $this->provider()->getCredential();
        $this->assertNotSame($a['key']->getThumbprint(), $b['key']->getThumbprint());
        $this->assertCount(2, $this->calls);
    }

    public function testRenewalAtTwoThirdsAndFallbackUntilExpiry()
    {
        $p = $this->provider();
        $first = $p->getCredential()['accessToken'];
        $this->clock += 599 * 1000; // just under 2/3 of 900 s
        $this->assertSame($first, $p->getCredential()['accessToken']);
        $this->assertCount(1, $this->calls);

        $this->clock += 2000; // past 600 s: renew
        $second = $p->getCredential()['accessToken'];
        $this->assertNotSame($first, $second);
        $this->assertCount(2, $this->calls);

        // renewal fails (503): keep serving the current credential, back off
        $this->clock += 601 * 1000;
        $this->queue = array(
            array('status' => 503, 'headers' => array(), 'body' => '{}'),
            array('status' => 503, 'headers' => array(), 'body' => '{}'),
            array('status' => 503, 'headers' => array(), 'body' => '{}'),
        );
        $this->assertSame($second, $p->getCredential()['accessToken']);
        $this->assertCount(5, $this->calls); // 3 attempts
        $this->assertSame($second, $p->getCredential()['accessToken']); // in backoff: no call
        $this->assertCount(5, $this->calls);

        // past expiry (900 s - 10 s margin): no fallback, error surfaces
        $this->clock = self::START_MS + 601000 + 891000;
        $this->queue = array(new \RuntimeException('down'), new \RuntimeException('down'), new \RuntimeException('down'));
        try {
            $p->getCredential();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('KEYLESS_EXCHANGE_UNAVAILABLE', $e->getCode());
            $this->assertSame(503, $e->getHttpStatusCode());
        }
    }

    public function testExchangeClockSkewRetriedOnce()
    {
        $serverDate = gmdate('D, d M Y H:i:s', intdiv(self::START_MS, 1000) + 300) . ' GMT';
        $skew = array('status' => 400, 'headers' => array('Date' => $serverDate), 'body' => '{"error":"invalid_dpop_proof"}');
        $this->queue = array($skew, 'ok');
        $p = $this->provider();
        $p->getCredential();
        $this->assertCount(2, $this->calls);
        $iat = json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $this->calls[1]['proof'])[1]), true)['iat'];
        $this->assertSame(intdiv(self::START_MS, 1000) + 300, $iat);

        // a second skew rejection is not retried again
        CredentialProvider::resetProcessState();
        $this->calls = array();
        $later = gmdate('D, d M Y H:i:s', intdiv(self::START_MS, 1000) + 900) . ' GMT';
        $this->queue = array(
            array('status' => 400, 'headers' => array('date' => $later), 'body' => '{"error":"invalid_dpop_proof"}'),
            array('status' => 400, 'headers' => array('date' => $serverDate), 'body' => '{"error":"invalid_dpop_proof"}'),
        );
        try {
            $this->provider()->getCredential();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('invalid_dpop_proof', $e->getCode());
        }
        $this->assertCount(2, $this->calls);
    }

    public function testClientErrorsAreNotRetried()
    {
        $this->queue = array(array('status' => 401, 'headers' => array(), 'body' => '{"error":"invalid_client","rzp_code":"X1"}'));
        try {
            $this->provider()->getCredential();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('invalid_client', $e->getCode());
            $this->assertSame('X1', $e->getRzpCode());
            $this->assertStringNotContainsString('aws.', $e->getMessage());
        }
        $this->assertCount(1, $this->calls);
    }

    public function testRejectsCredentialBoundToAnotherKeyOrMerchant()
    {
        $this->queue = array(array('status' => 200, 'headers' => array(), 'body' => json_encode(array(
            'access_token' => self::jwt(array('cnf' => array('jkt' => 'someone-else'))), 'token_type' => 'DPoP', 'expires_in' => 900))));
        try {
            $this->provider()->getCredential();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('KEYLESS_BAD_CREDENTIAL', $e->getCode());
        }
        $this->queue = array(array('status' => 200, 'headers' => array(), 'body' => json_encode(array(
            'access_token' => 'opaque', 'token_type' => 'DPoP', 'expires_in' => 900, 'razorpay_account_id' => 'acc_Other'))));
        $this->expectException(KeylessError::class);
        $this->provider(array('accountId' => 'acc_Mine'))->getCredential();
    }

    public function testPsr16CacheStoresTokenOnlyAndIsKeyedByThumbprint()
    {
        $cache = new ArrayCache();
        $a = $this->provider(array('cache' => $cache))->getCredential();
        $this->assertCount(1, $cache->data);
        $stored = array_values($cache->data)[0];
        $this->assertSame(array('accessToken', 'jkt', 'scope', 'accountId', 'obtainedAt', 'expiresAt', 'renewAt'), array_keys($stored));
        $this->assertStringNotContainsString('PRIVATE', serialize($cache->data));
        $this->assertSame(890, array_values($cache->ttls)[0]);
        $this->assertMatchesRegularExpression('/^rzp_keyless_[0-9a-f]{64}$/', array_keys($cache->data)[0]);

        // same process, token statics dropped (worker recycled its state) but key kept: shared cache hit
        CredentialProvider::resetProcessState(true);
        $b = $this->provider(array('cache' => $cache))->getCredential();
        $this->assertSame($a['accessToken'], $b['accessToken']);
        $this->assertCount(1, $this->calls);

        // restarted process: new key, so the stored entry is unreachable; exchange again
        CredentialProvider::resetProcessState();
        $c = $this->provider(array('cache' => $cache))->getCredential();
        $this->assertNotSame($a['accessToken'], $c['accessToken']);
        $this->assertCount(2, $this->calls);
        $this->assertCount(2, $cache->data);
    }

    public function testValidation()
    {
        foreach (array(
            array('mode' => 'prod'),
            array('clientId' => ''),
            array('algorithm' => 'HS256'),
            array('scopes' => array_map(function ($i) { return "s$i"; }, range(1, 21))),
        ) as $bad) {
            try {
                $this->provider($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        TokenSources::aws(array('awsGetWebIdentityToken' => 42));
    }

    public function testAwsSourceHidesSdkErrors()
    {
        $src = TokenSources::aws(array('awsGetWebIdentityToken' => function () {
            throw new \RuntimeException('secret detail: arn:aws:iam::123:role/x');
        }));
        try {
            $src(array('jkt' => 'j'));
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('aws token source failed: RuntimeException', $e->getMessage());
        }
    }
}
