<?php
// Run: php tests/signed-test.php — the signed request against a stubbed WordPress HTTP API.
define('ABSPATH', __DIR__);
define('SSP_WC_VERSION', 'test');
class WP_Error { public function __construct(public $code = '', public $message = '', public $data = null) {} }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_parse_url($u) { return parse_url($u); }
function wp_json_encode($v) { return json_encode($v); }
$transients = [];
function get_transient($k) { global $transients; return $transients[$k] ?? false; }
function set_transient($k, $v, $ttl) { global $transients; $transients[$k] = $v; }
function delete_transient($k) { global $transients; unset($transients[$k]); }
$calls = [];
$tokens = 0;
$reject = false;
function wp_remote_request($url, $args)
{
    global $calls, $tokens, $reject;
    $calls[] = [$url, $args];
    if (str_ends_with($url, '/access-token')) {
        return [200, json_encode(['access_token' => 'ssp_access_'.(++$tokens), 'expires_in' => 900])];
    }
    if ($reject) {
        $reject = false;

        return [401, '{}'];
    }

    return [200, json_encode(['data' => ['id' => 'x']])];
}
function wp_remote_retrieve_response_code($r) { return $r[0]; }
function wp_remote_retrieve_body($r) { return $r[1]; }
require __DIR__.'/../includes/class-ssp-api.php';

$fail = 0;
function check($name, $cond)
{
    global $fail;
    echo ($cond ? 'ok   ' : 'FAIL ').$name."\n";
    $fail += $cond ? 0 : 1;
}

$cnf = tempnam(sys_get_temp_dir(), 'cnf');
file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
openssl_pkey_export($key, $private, null, ['config' => $cnf]);
unlink($cnf);
$public = openssl_pkey_get_details($key)['key'];

$api = new SSP_WC_Api('https://pay.example.com', '', 'cid_1', 'sec', $private);
$api->create_payment(50000, 'all', 'ORDER-1', 'order-1-create');
$api->get_payment('x');
check('one token for two calls', $tokens === 1);

$valid = true;
foreach ($calls as [$url, $args]) {
    $h = $args['headers'];
    $body = $args['body'] ?? '';
    $canonical = implode("\n", ['cid_1', $args['method'], parse_url($url, PHP_URL_PATH), hash('sha256', $body), $h['X-Timestamp'], $h['X-Nonce'], hash('sha256', substr($h['Authorization'] ?? '', 7))]);
    $valid = $valid && openssl_verify($canonical, base64_decode($h['X-Signature']), $public, OPENSSL_ALGO_SHA256) === 1 && ! isset($h['X-API-Token']);
}
check('every request is signed over what was sent', $valid);

$reject = true;
$api->get_payment('x');
check('a 401 renews the token once', $tokens === 2);

$calls = [];
(new SSP_WC_Api('https://pay.example.com', 'ssp_old'))->get_payment('x');
check('a legacy token still goes in X-API-Token', ($calls[0][1]['headers']['X-API-Token'] ?? '') === 'ssp_old');

exit($fail ? 1 : 0);
