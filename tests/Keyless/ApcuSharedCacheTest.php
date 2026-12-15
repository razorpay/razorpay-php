<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Keyless\ApcuStore;
use Razorpay\Api\Keyless\CredentialProvider;
use Razorpay\Api\Keyless\Dpop;
use Razorpay\Api\Keyless\SenderKey;
use Razorpay\Api\Keyless\TokenSources;

class ArrayLogger
{
    public $warnings = array();

    public function warning($message, array $context = array())
    {
        $this->warnings[] = $message;
    }
}

/**
 * Host-wide cache in APCu. A "worker" here is a CredentialProvider created
 * after CredentialProvider::resetProcessState(): empty statics, as at the start
 * of every PHP-FPM request, with the same APCu segment.
 *
 * Run with APCu enabled for the CLI (apc.enable_cli=1); skipped otherwise. For
 * example, in any PHP CLI image with the docker-php-ext tooling:
 *   pecl install apcu && docker-php-ext-enable apcu \
 *     && echo 'apc.enable_cli=1' > /usr/local/etc/php/conf.d/zz-apcu.ini \
 *     && vendor/bin/phpunit tests/Keyless
 */
class ApcuSharedCacheTest extends TestCase
{
    const START_MS = 1765432100000;

    private $clock;
    private $exchanges;
    private $queue;
    private $onSleep;

    protected function setUp(): void
    {
        if (!ApcuStore::available()) {
            $this->markTestSkipped('APCu not enabled for the CLI (apc.enable_cli=1)');
        }
        apcu_clear_cache();
        CredentialProvider::resetProcessState();
        $this->clock = self::START_MS;
        $this->exchanges = 0;
        $this->queue = array();
        $this->onSleep = null;
    }

    private function exchange()
    {
        return function ($method, $url, array $headers, $body) {
            parse_str($body, $form);
            $jwk = json_decode(self::b64d(explode('.', $headers['DPoP'])[0]), true)['jwk'];
            $this->exchanges++;
            if ($this->queue) {
                $r = array_shift($this->queue);
                if ($r !== 'ok') {
                    return $r;
                }
            }
            return array('status' => 200, 'headers' => array(), 'body' => json_encode(array(
                'access_token' => CredentialProviderTest::jwt(array(
                    'cnf' => array('jkt' => Dpop::jwkThumbprint($jwk)), 'client_id' => $form['client_id'],
                    'mode' => $form['mode'], 'n' => $this->exchanges)),
                'token_type' => 'DPoP',
                'expires_in' => 900,
                'scope' => isset($form['scope']) ? $form['scope'] : '',
            )));
        };
    }

    /** A new worker (new request): empty process memory, same APCu. */
    private function worker(array $over = array())
    {
        CredentialProvider::resetProcessState();
        return new CredentialProvider(array_merge(array(
            'clientId' => 'client_a',
            'mode' => 'test',
            'scopes' => array('orders_read'),
            'tokenSource' => TokenSources::aws(array('awsGetWebIdentityToken' => function (array $p) {
                return 'aws.' . Dpop::b64url($p['Tags'][0]['Value']) . '.sig';
            })),
            'httpClient' => $this->exchange(),
            'now' => function () {
                return $this->clock;
            },
            'sleep' => function ($ms) {
                $this->clock += $ms;
                if ($this->onSleep) {
                    call_user_func($this->onSleep);
                }
            },
            'random' => function () {
                return 0.0;
            },
            'maxAttempts' => 1,
            'lockTtlMs' => 5000,
            'lockWaitMs' => 200,
        ), $over));
    }

    public static function b64d($s)
    {
        return base64_decode(strtr($s, '-_', '+/'));
    }

    private static function entryKeys()
    {
        $keys = array();
        foreach (new \APCUIterator('/^rzp_keyless:v1:[0-9a-f]{64}$/') as $item) {
            $keys[] = $item['key'];
        }
        return $keys;
    }

    private static function onlyEntryKey()
    {
        $keys = self::entryKeys();
        self::assertCount(1, $keys);
        return $keys[0];
    }

    private function lockAsAnotherWorker($k, $ttlMs = 5000)
    {
        $other = new ApcuStore(function () {
            return $this->clock;
        }, $ttlMs);
        $this->assertTrue($other->lock($k));
    }

    private static function cnfJkt($token)
    {
        return json_decode(self::b64d(explode('.', $token)[1]), true)['cnf']['jkt'];
    }

    public function testWorkersShareOneKeyAndToken()
    {
        $w1 = $this->worker();
        $this->assertTrue($w1->usesApcu());
        $a = $w1->getCredential();
        $b = $this->worker()->getCredential();
        $c = $this->worker()->getCredential();
        $this->assertSame(1, $this->exchanges, 'one exchange for the whole pool');
        $this->assertSame($a['accessToken'], $b['accessToken']);
        $this->assertSame($a['accessToken'], $c['accessToken']);
        // The rebuilt key is the key the token is bound to, and it signs.
        $this->assertSame($a['jkt'], $b['key']->getThumbprint());
        $this->assertSame(self::cnfJkt($b['accessToken']), $b['key']->getThumbprint());
        $proof = Dpop::createProof(array('key' => $b['key'], 'method' => 'GET', 'url' => 'https://api.razorpay.com/v1/orders',
            'iat' => 1, 'accessToken' => $b['accessToken']));
        $this->assertSame($a['jkt'], Dpop::jwkThumbprint(json_decode(self::b64d(explode('.', $proof)[0]), true)['jwk']));
    }

    public function testEntryHoldsKeyAndTokenTogetherWithTtlOfTheToken()
    {
        $cred = $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $v = apcu_fetch($k);
        $this->assertSame(array('alg', 'pem', 'jkt', 'keyBornAt', 'accessToken', 'scope', 'accountId', 'obtainedAt', 'expiresAt', 'renewAt'),
            array_keys($v));
        $this->assertSame($cred['accessToken'], $v['accessToken']);
        $this->assertSame($cred['expiresAt'], $v['expiresAt']);
        $info = null;
        foreach (new \APCUIterator('/^' . preg_quote($k, '/') . '$/') as $item) {
            $info = $item;
        }
        $this->assertEqualsWithDelta(($v['expiresAt'] - $this->clock) / 1000, $info['ttl'], 1);
        // The entry key names no secret.
        $this->assertStringNotContainsString($cred['accessToken'], $k);
    }

    public function testIsolationPerClientModeAccountScopes()
    {
        $base = $this->worker()->getCredential();
        $variants = array(
            array('clientId' => 'client_b'),
            array('mode' => 'live'),
            array('accountId' => 'acc_X1'),
            array('scopes' => array('payments_read')),
            array('algorithm' => 'ES256'),
        );
        foreach ($variants as $over) {
            $c = $this->worker($over)->getCredential();
            $this->assertNotSame($base['accessToken'], $c['accessToken'], json_encode($over));
            $this->assertNotSame($base['jkt'], $c['jkt'], json_encode($over));
        }
        $this->assertSame(6, $this->exchanges);
        $this->assertCount(6, self::entryKeys());
    }

    public function testSingleFlightRenewalAcrossWorkers()
    {
        $first = $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $this->clock = $first['renewAt'] + 1000; // renewal window
        $this->lockAsAnotherWorker($k); // worker A is renewing

        foreach (range(1, 3) as $i) {
            $c = $this->worker()->getCredential();
            $this->assertSame($first['accessToken'], $c['accessToken'], 'others keep the current token');
        }
        $this->assertSame(1, $this->exchanges, 'no renewal while the lock is held');

        // Worker A died: its lock deadline passes, the next worker takes over and renews.
        $this->clock += 5001;
        $renewed = $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertNotSame($first['accessToken'], $renewed['accessToken']);
        $this->assertSame($first['jkt'], $renewed['jkt'], 'same key until maxKeyAgeMs');
        $this->assertFalse(apcu_exists($k . ApcuStore::LOCK_SUFFIX), 'lock released');

        $after = $this->worker()->getCredential();
        $this->assertSame($renewed['accessToken'], $after['accessToken']);
        $this->assertSame(2, $this->exchanges);
    }

    public function testFailedRenewalKeepsCurrentTokenAndBacksOffForTheWholePool()
    {
        $first = $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $this->clock = $first['renewAt'] + 1000;
        $this->queue = array(array('status' => 503, 'headers' => array(), 'body' =>
            '{"error":"temporarily_unavailable","error_description":"The service is temporarily unavailable. Retry later."}'));

        $c = $this->worker()->getCredential();
        $this->assertSame($first['accessToken'], $c['accessToken']);
        $this->assertSame(2, $this->exchanges);
        // Other workers do not retry during the backoff.
        $this->worker()->getCredential();
        $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->clock += 2000; // past the backoff
        $renewed = $this->worker()->getCredential();
        $this->assertSame(3, $this->exchanges);
        $this->assertNotSame($first['accessToken'], $renewed['accessToken']);
        unset($k);
    }

    public function testWaitsForTheLockHolderInsteadOfExchanging()
    {
        $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $published = apcu_fetch($k);
        apcu_delete($k);
        $this->lockAsAnotherWorker($k);
        // The holder publishes while this worker waits.
        $this->onSleep = function () use ($k, $published) {
            apcu_store($k, $published, 600);
        };
        $c = $this->worker()->getCredential();
        $this->assertSame($published['accessToken'], $c['accessToken']);
        $this->assertSame(1, $this->exchanges);
    }

    public function testExchangesItselfWhenTheLockHolderNeverPublishes()
    {
        $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        apcu_delete($k);
        $this->lockAsAnotherWorker($k, 60000);
        $c = $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertSame($c['accessToken'], apcu_fetch($k)['accessToken']);
    }

    public function testEntryWithAnotherKeyIsNeverUsed()
    {
        $first = $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $v = apcu_fetch($k);
        $v['pem'] = (new SenderKey('RS256'))->exportForSharedMemory(); // key no longer the token's
        apcu_store($k, $v, 600);
        $c = $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertNotSame($first['accessToken'], $c['accessToken']);
        $this->assertSame(self::cnfJkt($c['accessToken']), $c['key']->getThumbprint());
    }

    public function testTokenBoundToAnotherKeyIsNeverUsed()
    {
        $first = $this->worker()->getCredential();
        $k = self::onlyEntryKey();
        $v = apcu_fetch($k);
        $v['accessToken'] = CredentialProviderTest::jwt(array('cnf' => array('jkt' => 'someone-elses-key')));
        apcu_store($k, $v, 600);
        $c = $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertSame(self::cnfJkt($c['accessToken']), $c['key']->getThumbprint());
        $this->assertNotSame($first['jkt'], $c['jkt'], 'a fresh key, not the suspect one');
    }

    public function testExpiredEntryIsNotUsed()
    {
        $first = $this->worker()->getCredential();
        $this->clock = $first['expiresAt'];
        $c = $this->worker()->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertNotSame($first['accessToken'], $c['accessToken']);
    }

    public function testKeyRotatesAfterMaxKeyAge()
    {
        $first = $this->worker(array('maxKeyAgeMs' => 60000))->getCredential();
        $this->clock = $first['renewAt'] + 1;
        $c = $this->worker(array('maxKeyAgeMs' => 60000))->getCredential();
        $this->assertNotSame($first['jkt'], $c['jkt']);
        $this->assertSame(self::cnfJkt($c['accessToken']), $c['key']->getThumbprint());
    }

    public function testLongRunningWorkerUsesProcessMemoryUntilRenewal()
    {
        $w = $this->worker();
        $a = $w->getCredential();
        apcu_clear_cache(); // even with APCu gone, the process copy serves
        $b = $w->getCredential();
        $this->assertSame($a['accessToken'], $b['accessToken']);
        $this->assertSame(1, $this->exchanges);
    }

    public function testBindingMismatchInvalidatesEverywhere()
    {
        $w = $this->worker();
        $a = $w->getCredential();
        $w->invalidate($a['accessToken']);
        $this->assertSame(array(), self::entryKeys());
        $b = $w->getCredential();
        $this->assertNotSame($a['accessToken'], $b['accessToken']);
    }

    public function testApcuOffKeepsPerProcessBehaviourAndWarnsOnce()
    {
        $logger = new ArrayLogger();
        $opts = array('apcu' => false, 'logger' => $logger, 'warnWithoutApcu' => true);
        $w = $this->worker($opts);
        $this->assertFalse($w->usesApcu());
        $a = $w->getCredential();
        $w->getCredential();
        $this->assertSame(1, $this->exchanges);
        $this->assertSame(array(), self::entryKeys(), 'nothing in APCu');
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('APCu', $logger->warnings[0]);
        $this->assertStringNotContainsString($a['accessToken'], $logger->warnings[0]);
        // A new request is a new process state: new key, new exchange.
        $b = $this->worker($opts)->getCredential();
        $this->assertSame(2, $this->exchanges);
        $this->assertNotSame($a['jkt'], $b['jkt']);
    }

    public function testNoWarningOnTheCliByDefault()
    {
        $logger = new ArrayLogger();
        $this->worker(array('apcu' => false, 'logger' => $logger))->getCredential();
        $this->assertSame(array(), $logger->warnings);
    }

    public function testFileBackedSegmentIsNotMemory()
    {
        $this->assertTrue(ApcuStore::memoryOnly(''));
        $this->assertTrue(ApcuStore::memoryOnly('/dev/zero'));
        $this->assertTrue(ApcuStore::memoryOnly('/apc.shm.XXXXXX'));
        $this->assertFalse(ApcuStore::memoryOnly('/tmp/apc.XXXXXX'));
    }
}
