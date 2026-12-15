<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Api;
use Razorpay\Api\Errors\KeylessError;
use Razorpay\Api\Errors\ServerError;
use Razorpay\Api\Keyless\CredentialProvider;
use Razorpay\Api\Keyless\Dpop;

/**
 * End to end through the public API (Api::withWorkloadIdentity -> entity call)
 * against a fake exchange + API on PHP's built-in server (fake/router.php),
 * which checks every proof with the reference verifier port.
 */
class KeylessEndToEndTest extends TestCase
{
    private static $proc;
    private static $port;
    private static $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/keyless-e2e-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $env = array_merge(getenv(), array('KEYLESS_FAKE_STATE' => self::$dir));
        self::$proc = proc_open(
            'exec ' . implode(' ', array_map('escapeshellarg', array(PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fake/router.php'))),
            array(0 => array('pipe', 'r'), 1 => array('file', self::$dir . '/server.out', 'a'), 2 => array('file', self::$dir . '/server.out', 'a')),
            $pipes, null, $env);
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', self::$port);
            if ($c) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        self::fail('fake server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
        }
        array_map('unlink', glob(self::$dir . '/*'));
        @rmdir(self::$dir);
        (new Api('', ''))->setBaseUrl('https://api.razorpay.com');
    }

    protected function setUp(): void
    {
        CredentialProvider::resetProcessState();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
        foreach (array('state.json', 'log.jsonl', 'config.json') as $f) {
            @unlink(self::$dir . '/' . $f);
        }
    }

    private function config(array $cfg)
    {
        file_put_contents(self::$dir . '/config.json', json_encode($cfg));
    }

    private function log()
    {
        $out = array();
        foreach (file(self::$dir . '/log.jsonl') ?: array() as $line) {
            $out[] = json_decode($line, true);
        }
        return $out;
    }

    private function api(array $over = array())
    {
        $base = 'http://127.0.0.1:' . self::$port;
        return Api::withWorkloadIdentity(array_merge(array(
            'clientId' => 'client_e2e',
            'mode' => 'test',
            'scopes' => array('orders_read', 'orders_create'),
            'source' => 'aws',
            'awsGetWebIdentityToken' => function (array $params) {
                // stands in for StsClient::getWebIdentityToken($params)
                return array('WebIdentityToken' => 'aws.' . Dpop::b64url($params['Tags'][0]['Value']) . '.sig');
            },
            'apiUrl' => $base,
            'exchangeUrl' => $base . '/v3/token',
        ), $over));
    }

    public function testGetAndPostWithDpop()
    {
        $api = $this->api();
        $api->order->all(array('count' => 10));
        $order = $api->order->create(array('amount' => 50000, 'currency' => 'INR', 'receipt' => 'r-1'));
        $this->assertSame('order_fake1', $order->id);

        $log = $this->log();
        $this->assertSame(array('/v3/token', '/v1/orders/', '/v1/orders/'), array_column($log, 'path'));
        foreach ($log as $entry) {
            $this->assertSame(array('ok' => true), $entry['verdict'], json_encode($entry));
            $this->assertTrue($entry['has_dpop']);
            $this->assertSame('RS256', $entry['proof_alg']);
        }
        $this->assertNull($log[0]['authorization_scheme']);
        $this->assertArrayNotHasKey('ath', $log[0]['proof_claims']);
        $this->assertSame('client_e2e', $log[0]['form']['client_id']);
        $this->assertSame('orders_create orders_read', $log[0]['form']['scope']);
        foreach (array(1, 2) as $i) {
            $this->assertSame('DPoP', $log[$i]['authorization_scheme']); // never Basic
            $this->assertArrayHasKey('ath', $log[$i]['proof_claims']);
            $this->assertArrayNotHasKey('rzp_bh', $log[$i]['proof_claims']); // contentHashes off by default
        }
        $this->assertStringEndsWith('/v1/orders/?count=10', $log[1]['url']);
        $this->assertSame('GET', $log[1]['proof_claims']['htm']);
        $this->assertSame('POST', $log[2]['proof_claims']['htm']);
        $this->assertNotSame($log[1]['proof_claims']['jti'], $log[2]['proof_claims']['jti']);
    }

    public function testContentHashesAndEs256()
    {
        $this->config(array('content_hashes' => true));
        $api = $this->api(array('contentHashes' => true, 'algorithm' => 'ES256'));
        $api->order->all(array('count' => 10, 'skip' => 0));
        $api->order->create(array('amount' => 100, 'currency' => 'INR'));
        $log = $this->log();
        $this->assertCount(3, $log);
        foreach (array(1, 2) as $i) {
            $this->assertSame(array('ok' => true), $log[$i]['verdict']);
            $this->assertSame('ES256', $log[$i]['proof_alg']);
            $this->assertSame(Dpop::hashB64url($log[$i]['body']), $log[$i]['proof_claims']['rzp_bh']);
            $this->assertSame(Dpop::hashB64url(Dpop::rawQuery($log[$i]['url'])), $log[$i]['proof_claims']['rzp_qh']);
        }
    }

    public function testApiClockSkewRetriedOnceForEveryMethod()
    {
        $this->config(array('api_offset' => 300));
        $api = $this->api();
        $api->order->all(array('count' => 1));
        $api->order->create(array('amount' => 100, 'currency' => 'INR'));
        $log = $this->log();
        $this->assertSame(array(200, 401, 200, 200), array_column($log, 'status'));
        $this->assertSame('dpop_clock_skew', $log[1]['verdict']['reason']);
        $this->assertGreaterThanOrEqual(295, $log[2]['proof_claims']['iat'] - $log[1]['proof_claims']['iat']);
        $this->assertNotSame($log[1]['proof_claims']['jti'], $log[2]['proof_claims']['jti']);
        // clock is now corrected: the POST went through first time
        $this->assertSame('POST', $log[3]['method']);
    }

    public function testExchangeClockSkewRetriedOnce()
    {
        $this->config(array('exchange_offset' => -300, 'api_offset' => -300));
        $this->api()->order->all();
        $this->assertSame(array(400, 200, 200), array_column($this->log(), 'status'));
    }

    public function testFailedPostIsNeverRetried()
    {
        $this->config(array('fail_post_status' => 503));
        $api = $this->api();
        try {
            $api->order->create(array('amount' => 100, 'currency' => 'INR'));
            $this->fail('expected ServerError');
        } catch (ServerError $e) {
            $this->assertSame(503, $e->getHttpStatusCode());
        }
        $posts = array_filter($this->log(), function ($e) {
            return $e['method'] === 'POST' && $e['path'] !== '/v3/token';
        });
        $this->assertCount(1, $posts);
    }

    public function testCredentialReusedAcrossApiInstancesInProcess()
    {
        $this->api()->order->all();
        $this->api()->order->all();
        $this->assertSame(array('/v3/token', '/v1/orders/', '/v1/orders/'), array_column($this->log(), 'path'));
    }

    public function testKeySecretClientUnchanged()
    {
        $this->api()->order->all();
        $api = new Api('key_dummy', 'secret_dummy'); // resets keyless
        $api->setBaseUrl('http://127.0.0.1:' . self::$port);
        $this->assertNull(Api::getKeyless());
        $api->order->all();
        $last = array_slice($this->log(), -1)[0];
        $this->assertSame('Basic', $last['authorization_scheme']);
        $this->assertFalse($last['has_dpop']);
    }

    public function testRejectsMixedCredentials()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->api(array('key' => 'key_dummy'));
    }
    public function testEdgeRefusalRaisesKeylessErrorWithReason()
    {
        $this->config(array('edge_refusal' => array(401, 'identity_suspended',
            'The workload identity of this access token is not active')));
        try {
            $this->api()->order->all();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('identity_suspended', $e->getReason());
            $this->assertSame(401, $e->getHttpStatusCode());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testReplayStoreDownFailsTheWriteOnceWithARetryableError()
    {
        $this->config(array('edge_replay_store_down' => true));
        try {
            $this->api()->order->create(array('amount' => 100, 'currency' => 'INR'));
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame(503, $e->getHttpStatusCode());
            $this->assertSame('SERVER_ERROR', $e->getCode());
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('Idempotency-Key', $e->getDescription());
        }
        $posts = array_filter($this->log(), function ($e) {
            return $e['method'] === 'POST' && $e['path'] !== '/v3/token';
        });
        $this->assertCount(1, $posts, 'a write is never replayed');
    }

    public function testBindingMismatchDropsTheCredential()
    {
        $this->config(array('edge_refusal' => array(401, 'dpop_binding_mismatch',
            'The DPoP proof is not bound to this access token')));
        try {
            $this->api()->order->all();
            $this->fail('expected KeylessError');
        } catch (KeylessError $e) {
            $this->assertSame('dpop_binding_mismatch', $e->getReason());
        }
        $this->config(array());
        $this->api()->order->all();
        $this->assertSame(array('/v3/token', '/v1/orders/', '/v3/token', '/v1/orders/'), array_column($this->log(), 'path'));
    }
}
