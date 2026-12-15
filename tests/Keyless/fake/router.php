<?php
// Tiny fake of the token exchange (POST /v3/token) and the API (/v1/*) for the
// keyless end-to-end test. Run with `php -S 127.0.0.1:<port> router.php` and
// KEYLESS_FAKE_STATE=<dir> holding config.json; it writes state.json and log.jsonl there.
// Proofs are checked with the PHP port of the reference verifier.

require __DIR__ . '/../../../vendor/autoload.php';

use Razorpay\Api\Keyless\Dpop;
use Razorpay\Tests\Keyless\Support\ReferenceVerifier;

$dir = getenv('KEYLESS_FAKE_STATE');
$cfg = json_decode((string) @file_get_contents("$dir/config.json"), true) ?: array();
$st = json_decode((string) @file_get_contents("$dir/state.json"), true) ?: array('tokens' => array(), 'seen' => array(), 'n' => 0);

$method = $_SERVER['REQUEST_METHOD'];
$uri = $_SERVER['REQUEST_URI'];
$url = 'http://' . $_SERVER['HTTP_HOST'] . $uri;
$path = parse_url($uri, PHP_URL_PATH);
$body = file_get_contents('php://input');
$hdrs = array_change_key_case(getallheaders(), CASE_LOWER);
$proof = isset($hdrs['dpop']) ? $hdrs['dpop'] : null;
$log = array('method' => $method, 'path' => $path, 'url' => $url, 'body' => $body,
    'authorization_scheme' => isset($hdrs['authorization']) ? strtok($hdrs['authorization'], ' ') : null,
    'has_dpop' => $proof !== null);

function respond($status, $payload, $now, array $extra = array())
{
    global $dir, $st, $log;
    $log['status'] = $status;
    file_put_contents("$dir/state.json", json_encode($st));
    file_put_contents("$dir/log.jsonl", json_encode($log) . "\n", FILE_APPEND);
    http_response_code($status);
    header('Content-Type: application/json');
    header('Date: ' . gmdate('D, d M Y H:i:s', $now) . ' GMT');
    foreach ($extra as $h) {
        header($h, true, $status); // PHP turns any response with WWW-Authenticate into a 401 otherwise
    }
    echo json_encode($payload);
    exit;
}

if ($proof !== null) {
    $parts = explode('.', $proof);
    $log['proof_claims'] = json_decode((string) ReferenceVerifier::b64urlDecodeStrict($parts[1]), true);
    $h = json_decode((string) ReferenceVerifier::b64urlDecodeStrict($parts[0]), true);
    $jkt = isset($h['jwk']) ? Dpop::jwkThumbprint($h['jwk']) : null;
    $log['proof_alg'] = isset($h['alg']) ? $h['alg'] : null;
}

if ($path === '/v3/token') {
    $now = time() + (isset($cfg['exchange_offset']) ? $cfg['exchange_offset'] : 0);
    $seen = array();
    $v = ReferenceVerifier::verify(array('method' => $method, 'url' => $url, 'body' => $body), $proof, array('now' => $now), $seen);
    $log['verdict'] = $v;
    if (!$v['ok']) {
        // auth-service ExchangeError: generic description, exact reason only in its logs
        respond(400, array('error' => 'invalid_dpop_proof', 'error_description' => 'The DPoP proof is invalid.'), $now);
    }
    parse_str($body, $form);
    $log['form'] = array_diff_key($form, array('client_assertion' => 1));
    $okForm = $form['grant_type'] === 'client_credentials'
        && $form['client_assertion_type'] === 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'
        && in_array($form['mode'], array('test', 'live'), true)
        && $form['client_assertion'] === 'aws.' . Dpop::b64url($jkt) . '.sig'; // AWS tag rzp_jkt binds the assertion to the key
    if (!$okForm) {
        respond(401, array('error' => 'invalid_client', 'error_description' => 'Client authentication failed.'), $now,
            array('WWW-Authenticate: DPoP error="invalid_client", algs="RS256 ES256"'));
    }
    $st['n']++;
    $token = Dpop::b64url('{"alg":"none"}') . '.' . Dpop::b64url(json_encode(array(
        'cnf' => array('jkt' => $jkt), 'client_id' => $form['client_id'], 'mode' => $form['mode'], 'n' => $st['n']))) . '.sig';
    $st['tokens'][$token] = $jkt;
    respond(200, array('access_token' => $token, 'token_type' => 'DPoP',
        'expires_in' => isset($cfg['expires_in']) ? $cfg['expires_in'] : 900, 'scope' => isset($form['scope']) ? $form['scope'] : ''), $now);
}

$now = time() + (isset($cfg['api_offset']) ? $cfg['api_offset'] : 0);
$auth = isset($hdrs['authorization']) ? $hdrs['authorization'] : '';
if (strpos($auth, 'DPoP ') !== 0) {
    // key / secret client: echo the scheme, nothing to verify here
    respond(200, array('entity' => 'collection', 'count' => 0, 'items' => array()), $now);
}
$token = substr($auth, 5);
if (!isset($st['tokens'][$token])) {
    respond(401, array('error' => array('code' => 'BAD_REQUEST_ERROR', 'description' => 'unknown token')), $now);
}
// Edge jwt-x dpop/response.lua body (http-signature-auth error_body) and header
function edge_refusal($status, $reason, $description, $now)
{
    respond($status, array('error' => array('code' => 'BAD_REQUEST_ERROR', 'description' => $description,
        'source' => 'NA', 'step' => 'NA', 'reason' => $reason, 'metadata' => new stdClass())), $now,
        array('WWW-Authenticate: DPoP algs="ES256 RS256"'));
}
if (!empty($cfg['edge_refusal'])) {
    edge_refusal($cfg['edge_refusal'][0], $cfg['edge_refusal'][1], $cfg['edge_refusal'][2], $now);
}
if ($method === 'POST' && !empty($cfg['edge_replay_store_down'])) {
    respond(503, array('error' => array('code' => 'SERVER_ERROR',
        'description' => 'The service is temporarily unavailable. Retry with an Idempotency-Key header.')), $now,
        array('WWW-Authenticate: DPoP algs="ES256 RS256"'));
}
$seen = $st['seen'];
$v = ReferenceVerifier::verify(array('method' => $method, 'url' => $url, 'body' => $body), $proof, array(
    'now' => $now, 'accessToken' => $token, 'cnfJkt' => $st['tokens'][$token],
    'contentHashes' => !empty($cfg['content_hashes'])), $seen);
$st['seen'] = $seen;
$log['verdict'] = $v;
if (!$v['ok']) {
    edge_refusal(401, $v['reason'], 'The DPoP proof was refused', $now);
}
if ($method === 'POST' && !empty($cfg['fail_post_status'])) {
    respond((int) $cfg['fail_post_status'], array('error' => array('code' => 'SERVER_ERROR', 'description' => 'boom')), $now);
}
if ($method === 'POST' && rtrim($path, '/') === '/v1/orders') {
    $in = json_decode($body, true);
    respond(200, array('id' => 'order_fake1', 'entity' => 'order', 'amount' => $in['amount'], 'currency' => $in['currency']), $now);
}
respond(200, array('entity' => 'collection', 'count' => 0, 'items' => array()), $now);
