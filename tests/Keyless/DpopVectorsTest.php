<?php

namespace Razorpay\Tests\Keyless;

use PHPUnit\Framework\TestCase;
use Razorpay\Api\Keyless\Dpop;
use Razorpay\Api\Keyless\SenderKey;
use Razorpay\Tests\Keyless\Support\Es256TestKey;
use Razorpay\Tests\Keyless\Support\ReferenceVerifier;

/**
 * Shared DPoP vectors (fixtures/dpop, copied from spec/dpop): deterministic
 * outputs must match expected.json byte for byte, and every verdict case is
 * signed here with SDK SenderKeys (generated at run time, never stored) and
 * checked against the PHP port of the reference verifier.
 */
class DpopVectorsTest extends TestCase
{
    private static $inputs;
    private static $expected;
    private static $keys;

    public static function setUpBeforeClass(): void
    {
        $dir = __DIR__ . '/fixtures/dpop/';
        self::$inputs = json_decode(file_get_contents($dir . 'inputs.json'), true);
        self::$expected = json_decode(file_get_contents($dir . 'expected.json'), true);
        self::$keys = array(
            // ES256 is not an SDK algorithm (D4): test-only keys sign the proofs verifiers must refuse
            'ES256' => array(new Es256TestKey(), new Es256TestKey()),
            'RS256' => array(new SenderKey('RS256'), new SenderKey('RS256')),
        );
    }

    private function deterministic()
    {
        $in = self::$inputs;
        $out = array();
        foreach ($in['thumbprint'] as $c) {
            $out['thumbprint'][] = array('name' => $c['name'], 'thumbprint_input' => Dpop::thumbprintInput($c['jwk']), 'jkt' => Dpop::jwkThumbprint($c['jwk']));
        }
        foreach ($in['ath'] as $c) {
            $out['ath'][] = array('name' => $c['name'], 'ath' => Dpop::hashB64url($c['access_token']));
        }
        foreach ($in['body_hash'] as $c) {
            $body = isset($c['body_hex']) ? hex2bin($c['body_hex']) : $c['body'];
            $out['body_hash'][] = array('name' => $c['name'], 'rzp_bh' => Dpop::hashB64url($body));
        }
        foreach ($in['query_hash'] as $c) {
            $out['query_hash'][] = array('name' => $c['name'], 'rzp_qh' => Dpop::hashB64url($c['query']));
        }
        foreach ($in['htu'] as $c) {
            $q = Dpop::rawQuery($c['url']);
            $out['htu'][] = array('name' => $c['name'], 'htu' => Dpop::htuFromUrl($c['url']), 'raw_query' => $q, 'rzp_qh' => Dpop::hashB64url($q));
        }
        foreach ($in['htu_parts'] as $c) {
            $out['htu_parts'][] = array('name' => $c['name'], 'htu' => Dpop::normaliseHtu($c['scheme'], $c['host'], $c['path']));
        }
        foreach ($in['signing_input'] as $c) {
            $header = Dpop::proofHeader($c['alg'], $c['jwk']);
            $claims = Dpop::proofClaims($c['claims']);
            $si = Dpop::signingInput($header, $claims);
            list($h, $p) = explode('.', $si);
            $out['signing_input'][] = array(
                'name' => $c['name'],
                'header_json' => Dpop::json($header),
                'payload_json' => Dpop::json($claims),
                'header_b64' => $h,
                'payload_b64' => $p,
                'signing_input' => $si,
            );
        }
        return $out;
    }

    public function testDeterministicVectorsMatchExpectedJson()
    {
        $got = $this->deterministic();
        $this->assertSame(array_keys(self::$expected), array_keys($got));
        $n = 0;
        foreach (self::$expected as $section => $cases) {
            $this->assertCount(count($cases), $got[$section], $section);
            foreach ($cases as $i => $want) {
                $this->assertSame($want, $got[$section][$i], "$section/{$want['name']}");
                $n++;
            }
        }
        $this->assertGreaterThan(30, $n);
    }

    public function testKnownRfcValues()
    {
        foreach (self::$inputs['thumbprint'] as $c) {
            if (isset($c['known_jkt'])) {
                $this->assertSame($c['known_jkt'], Dpop::jwkThumbprint($c['jwk']), $c['name']);
            }
        }
        foreach (self::$inputs['ath'] as $c) {
            if (isset($c['known_ath'])) {
                $this->assertSame($c['known_ath'], Dpop::hashB64url($c['access_token']), $c['name']);
            }
        }
        foreach (self::$inputs['body_hash'] as $c) {
            if (isset($c['known_rzp_bh'])) {
                $this->assertSame($c['known_rzp_bh'], Dpop::hashB64url($c['body']), $c['name']);
            }
        }
        foreach (self::$inputs['query_hash'] as $c) {
            if (isset($c['known_rzp_qh'])) {
                $this->assertSame($c['known_rzp_qh'], Dpop::hashB64url($c['query']), $c['name']);
            }
        }
    }

    // ---------- verdict cases (port of run.mjs makeProof) ----------

    private static function applyOverrides(array $obj, array $over)
    {
        foreach ($over as $k => $v) {
            if ($v === null) {
                unset($obj[$k]);
            } else {
                $obj[$k] = $v;
            }
        }
        return $obj;
    }

    private function resolveRequest($r)
    {
        $V = self::$inputs['verdict'];
        if ($r === 'post') {
            return $V['post_request'];
        }
        return $r === null ? $V['default_request'] : $r;
    }

    private function makeProof(array $c, $alg, array $request, $iat, $jti)
    {
        $V = self::$inputs['verdict'];
        $s = isset($c['sign']) ? $c['sign'] : array();
        list($main, $other) = self::$keys[$alg];
        $otherKty = self::$keys[$alg === 'ES256' ? 'RS256' : 'ES256'][0];
        $resource = !(isset($c['resource']) && $c['resource'] === false);
        $claims = Dpop::proofClaims(array(
            'htm' => $request['method'],
            'htu' => Dpop::htuFromUrl($request['url']),
            'iat' => $iat,
            'jti' => $jti,
            'ath' => $resource ? Dpop::hashB64url($V['access_token']) : null,
            'rzp_bh' => $resource ? Dpop::hashB64url($request['body']) : null,
            'rzp_qh' => $resource ? Dpop::hashB64url(Dpop::rawQuery($request['url'])) : null,
        ));
        $claims = self::applyOverrides($claims, isset($s['claims']) ? $s['claims'] : array());
        $header = Dpop::proofHeader($alg, !empty($s['jwk_from_other_kty']) ? $otherKty->getPublicJwk() : $main->getPublicJwk());
        if (!empty($s['jwk_add_private_d'])) {
            // The verifier must reject any private member; a random value is enough,
            // so no real private key material is ever exported.
            $header['jwk']['d'] = Dpop::b64url(random_bytes(32));
        }
        $header = self::applyOverrides($header, isset($s['header']) ? $s['header'] : array());
        $input = Dpop::signingInput($header, $claims);
        $mode = isset($s['signature']) ? $s['signature'] : null;
        if ($mode === 'random32') {
            $sig = random_bytes(32);
        } elseif ($mode === 'empty') {
            $sig = '';
        } else {
            $sig = (!empty($s['other_key_signs']) ? $other : $main)->sign($input);
            if ($mode === 'flip') {
                $sig[strlen($sig) - 1] = chr(ord($sig[strlen($sig) - 1]) ^ 0x01);
            }
            if ($mode === 'der') {
                $sig = ReferenceVerifier::rawToDer($sig);
            }
        }
        $jws = $input . '.' . Dpop::b64url($sig);
        $deliver = isset($c['deliver']) ? $c['deliver'] : null;
        if ($deliver === 'drop_signature_part') {
            $jws = $input;
        }
        if ($deliver === 'swap_payload_htm_post') {
            $p = explode('.', $jws);
            $jws = $p[0] . '.' . Dpop::b64url(Dpop::json(array_merge($claims, array('htm' => 'POST')))) . '.' . $p[2];
        }
        if ($deliver === 'none') {
            return null;
        }
        return $deliver === 'twice' ? array($jws, $jws) : $jws;
    }

    public function verdictProvider()
    {
        $inputs = json_decode(file_get_contents(__DIR__ . '/fixtures/dpop/inputs.json'), true);
        $out = array();
        foreach ($inputs['verdict']['cases'] as $c) {
            foreach (isset($c['algs']) ? $c['algs'] : $inputs['verdict']['algs'] as $alg) {
                $out["$alg/{$c['name']}"] = array($c, $alg);
            }
        }
        return $out;
    }

    /** @dataProvider verdictProvider */
    public function testVerdictCase(array $c, $alg)
    {
        $V = self::$inputs['verdict'];
        list($main, $other) = self::$keys[$alg];
        $signed = $this->resolveRequest(isset($c['request']) ? $c['request'] : null);
        $v = isset($c['verify']) ? $c['verify'] : array();
        $req = array(
            'method' => isset($v['method']) ? $v['method'] : $signed['method'],
            'url' => isset($v['url']) ? $v['url'] : $signed['url'],
            'body' => isset($v['body']) ? $v['body'] : $signed['body'],
        );
        $resource = !(isset($c['resource']) && $c['resource'] === false);
        $jti = Dpop::b64url(random_bytes(16));
        $opts = array(
            'now' => $V['now'],
            'contentHashes' => isset($c['content_hashes']) ? $c['content_hashes'] : true, // vectors cover the full profile
            'accessToken' => $resource ? (isset($v['access_token']) ? $v['access_token'] : $V['access_token']) : null,
            'cnfJkt' => $resource ? ((isset($v['cnf']) && $v['cnf'] === 'other') ? $other : $main)->getThumbprint() : null,
        );
        $seen = array();
        $iatOffset = isset($c['sign']['iat_offset']) ? $c['sign']['iat_offset'] : 0;
        $proof = $this->makeProof($c, $alg, $signed, $V['now'] + $iatOffset, $jti);
        $res = ReferenceVerifier::verify($req, $proof, $opts, $seen);
        if (!empty($c['replay'])) {
            $this->assertSame(array('ok' => true), $res, 'first use');
            $again = $proof;
            if (!empty($c['replay_after_s'])) {
                $opts['now'] += $c['replay_after_s'];
                if (!empty($c['resign_iat'])) {
                    $again = $this->makeProof($c, $alg, $signed, $opts['now'], $jti);
                }
            }
            $res = ReferenceVerifier::verify($req, $again, $opts, $seen);
        }
        $this->assertSame($c['want'], $res);
    }

    /** D2: with the content-hash option off (default) a proof without rzp_bh / rzp_qh is accepted. */
    public function testSdkProofDefaultOffContentHashes()
    {
        $V = self::$inputs['verdict'];
        foreach (array('RS256') as $alg) {
            $key = self::$keys[$alg][0];
            $at = 'opaque-access-token-for-tests';
            $proof = Dpop::createProof(array('key' => $key, 'method' => 'post', 'url' => 'https://api.razorpay.com/v1/orders', 'iat' => $V['now'], 'accessToken' => $at, 'body' => '{}'));
            $payload = json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $proof)[1]), true);
            $this->assertSame(array('htm', 'htu', 'iat', 'jti', 'ath'), array_keys($payload));
            $seen = array();
            $res = ReferenceVerifier::verify(array('method' => 'POST', 'url' => 'https://api.razorpay.com/v1/orders?x=1', 'body' => '{}'), $proof,
                array('now' => $V['now'], 'accessToken' => $at, 'cnfJkt' => $key->getThumbprint()), $seen);
            $this->assertSame(array('ok' => true), $res, $alg);
        }
    }

    /** contentHashes on: SDK proofs carry rzp_bh / rzp_qh and pass the full profile check. */
    public function testSdkProofWithContentHashes()
    {
        $V = self::$inputs['verdict'];
        foreach (array('RS256') as $alg) {
            $key = self::$keys[$alg][0];
            $r = $V['post_request'];
            $url = 'https://API.razorpay.com:443/v1/orders?expand[]=payments';
            $proof = Dpop::createProof(array('key' => $key, 'method' => 'POST', 'url' => $url, 'iat' => $V['now'], 'accessToken' => $V['access_token'], 'body' => $r['body'], 'contentHashes' => true));
            $seen = array();
            $opts = array('now' => $V['now'], 'accessToken' => $V['access_token'], 'cnfJkt' => $key->getThumbprint(), 'contentHashes' => true);
            $this->assertSame(array('ok' => true), ReferenceVerifier::verify(array('method' => 'POST', 'url' => $url, 'body' => $r['body']), $proof, $opts, $seen));
            $this->assertSame(6, ReferenceVerifier::verify(array('method' => 'POST', 'url' => $url, 'body' => $r['body'] . ' '), Dpop::createProof(array('key' => $key, 'method' => 'POST', 'url' => $url, 'iat' => $V['now'], 'accessToken' => $V['access_token'], 'body' => $r['body'], 'contentHashes' => true)), $opts, $seen)['check']);
            // token request: no ath, no content hashes
            $tp = Dpop::createProof(array('key' => $key, 'method' => 'POST', 'url' => 'https://auth.razorpay.com/v3/token', 'iat' => $V['now'], 'contentHashes' => true));
            $payload = json_decode(ReferenceVerifier::b64urlDecodeStrict(explode('.', $tp)[1]), true);
            $this->assertSame(array('htm', 'htu', 'iat', 'jti'), array_keys($payload));
        }
    }

    public function testSenderKeyIsRs256Only()
    {
        foreach (array('ES256', 'HS256', 'none') as $alg) {
            try {
                new SenderKey($alg);
                $this->fail("$alg accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('only RS256', $e->getMessage());
            }
        }
        $this->assertSame(array('RS256'), Dpop::ALLOWED_ALGS);
    }

    public function testSenderKeyNeverExposesPrivateKey()
    {
        $key = self::$keys['RS256'][0];
        $this->assertSame(array('alg' => 'RS256', 'jkt' => $key->getThumbprint()), json_decode(json_encode($key), true));
        $this->assertStringNotContainsString('PRIVATE', print_r($key, true));
        $this->assertSame(array('e', 'kty', 'n'), array_keys($key->getPublicJwk()));
        $this->assertSame(256, strlen($key->sign('x')));
        $this->expectException(\LogicException::class);
        serialize($key);
    }
}
