<?php

namespace Razorpay\Api\Keyless;

/**
 * Host-wide credential cache for PHP-FPM / mod_php, in APCu shared memory.
 *
 * Under PHP-FPM every request starts with empty statics, so without a shared
 * cache each request makes a sender key, calls STS and POST /v3/token before
 * the real call. With APCu the workers of one pool share one entry per
 * (mode, client, account, scopes, algorithm):
 *
 *   ['alg', 'pem', 'jkt', 'keyBornAt', 'accessToken', 'scope', 'accountId',
 *    'obtainedAt', 'expiresAt', 'renewAt']
 *
 * The sender key and the token bound to it are one value, written and read in
 * one apcu_store / apcu_fetch, so a worker can never see a token with another
 * key. Readers also check that the key's thumbprint is the token's cnf.jkt.
 *
 * Trust boundary: APCu memory is readable by any PHP code running in the same
 * pool (same master process, same Unix user). That code can already read this
 * process's memory, environment and the AWS role credentials that mint new
 * tokens, so the shared entry adds no new reader. It is never written to disk:
 * the store refuses to run when apc.mmap_file_mask points at a regular file
 * (file-backed segment); the default anonymous mapping and POSIX shm are memory.
 * Keep untrusted code in a separate FPM pool (separate APCu segment).
 *
 * Single-flight renewal: one worker renews, holding a lock entry created with
 * apcu_add. The lock value is its deadline (ms); a lock past its deadline
 * belongs to a worker that died and is taken over with apcu_cas, and the APCu
 * TTL removes it anyway. While one worker renews, the others keep using the
 * current token until it expires.
 */
final class ApcuStore
{
    const PREFIX = 'rzp_keyless:v1:';
    const LOCK_SUFFIX = ':lock';

    /** @var bool|null */
    private static $usable = null;

    /** @var string|null why APCu is not used, for the one-time warning */
    private static $whyNot = null;

    /**
     * True when APCu can be used: extension loaded and enabled for this SAPI
     * (CLI needs apc.enable_cli=1) and the segment is not file-backed.
     */
    public static function available()
    {
        if (self::$usable === null) {
            if (!function_exists('apcu_enabled') || !apcu_enabled()) {
                self::$usable = false;
                self::$whyNot = 'APCu is not installed or not enabled';
            } elseif (!self::memoryOnly(ini_get('apc.mmap_file_mask'))) {
                self::$usable = false;
                self::$whyNot = 'apc.mmap_file_mask maps APCu to a file; the SDK keeps key material off disk';
            } else {
                self::$usable = true;
            }
        }
        return self::$usable;
    }

    /** @return string|null */
    public static function whyNotAvailable()
    {
        self::available();
        return self::$whyNot;
    }

    /** @internal tests only */
    public static function resetDetection()
    {
        self::$usable = null;
        self::$whyNot = null;
    }

    /**
     * apc.mmap_file_mask: empty (anonymous mmap, the default), /dev/zero
     * (anonymous) or a POSIX shm name containing ".shm" are memory. Anything
     * else is an mkstemp() file template: a file-backed segment.
     */
    public static function memoryOnly($mask)
    {
        $mask = (string) $mask;
        return $mask === '' || $mask === '/dev/zero' || strpos($mask, '.shm') !== false;
    }

    private $now;
    private $lockTtlMs;

    public function __construct(callable $now, $lockTtlMs)
    {
        $this->now = $now;
        $this->lockTtlMs = (int) $lockTtlMs;
    }

    public static function entryKey($fingerprint)
    {
        return self::PREFIX . hash('sha256', $fingerprint);
    }

    /** @return array|null the raw entry; the caller validates it */
    public function fetch($key)
    {
        $ok = false;
        $v = apcu_fetch($key, $ok);
        return $ok && is_array($v) ? $v : null;
    }

    public function store($key, array $entry)
    {
        $ttl = (int) ceil(($entry['expiresAt'] - $this->nowMs()) / 1000);
        if ($ttl > 0) {
            apcu_store($key, $entry, $ttl);
        }
    }

    public function delete($key)
    {
        apcu_delete($key);
    }

    /** Deletes the entry only if it still holds this token (another worker may have renewed). */
    public function deleteIfToken($key, $accessToken)
    {
        $cur = $this->fetch($key);
        if ($cur !== null && isset($cur['accessToken']) && hash_equals((string) $cur['accessToken'], (string) $accessToken)) {
            apcu_delete($key);
        }
    }

    /** Tries to become the one worker that renews. */
    public function lock($key)
    {
        $lk = $key . self::LOCK_SUFFIX;
        $now = $this->nowMs();
        $deadline = $now + $this->lockTtlMs;
        if (apcu_add($lk, $deadline, $this->ttlSeconds($this->lockTtlMs))) {
            return true;
        }
        // The holder died (or its backoff ended): take the lock over, atomically.
        $ok = false;
        $cur = apcu_fetch($lk, $ok);
        if ($ok && is_int($cur) && $cur <= $now) {
            return apcu_cas($lk, $cur, $deadline);
        }
        return !$ok && apcu_add($lk, $deadline, $this->ttlSeconds($this->lockTtlMs));
    }

    public function unlock($key)
    {
        apcu_delete($key . self::LOCK_SUFFIX);
    }

    /** Keeps the lock until $untilMs so no worker retries a failing renewal before then. */
    public function holdUntil($key, $untilMs)
    {
        apcu_store($key . self::LOCK_SUFFIX, (int) $untilMs, $this->ttlSeconds($untilMs - $this->nowMs()));
    }

    private function ttlSeconds($ms)
    {
        return max(1, (int) ceil($ms / 1000) + 1);
    }

    private function nowMs()
    {
        return (int) call_user_func($this->now);
    }
}
