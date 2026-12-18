<?php
// Run: php tests/signed.php
spl_autoload_register(function (string $class) {
    if (str_starts_with($class, 'Solosmartpay\\')) {
        require __DIR__.'/../src/'.str_replace('\\', '/', substr($class, 13)).'.php';
    }
});

$fail = 0;
function check(string $name, bool $cond): void
{
    global $fail;
    echo ($cond ? 'ok   ' : 'FAIL ').$name."\n";
    $fail += $cond ? 0 : 1;
}

// some static PHP builds ship without openssl.cnf, so give OpenSSL an empty one
$cnf = tempnam(sys_get_temp_dir(), 'cnf');
file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
openssl_pkey_export($key, $private, null, ['config' => $cnf]);
unlink($cnf);
$public = openssl_pkey_get_details($key)['key'];

$calls = [];
$tokens = 0;
$reject = false;
$saved = null;
$transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$tokens, &$reject): array {
    $calls[] = [$method, $url, $headers, $body];
    if (str_ends_with($url, '/access-token')) {
        return [200, json_encode(['access_token' => 'ssp_access_'.(++$tokens), 'expires_in' => 900, 'sandbox' => true]), ''];
    }
    if ($reject) {
        $reject = false;

        return [401, '{}', ''];
    }

    return [200, json_encode(['data' => ['id' => 'x']]), ''];
};
$credential = ['client_id' => 'cid_1', 'client_secret' => 'sec', 'private_key' => $private,
    'load' => function () use (&$saved) { return $saved; }, 'save' => function (array $token) use (&$saved) { $saved = $token; }];
$ssp = new Solosmartpay\Client($credential, 'https://pay.example.com/v1/', transport: $transport);
$ssp->createQris(5000, 'order-0001');
$ssp->getQris('x?a');
check('one token for two calls', $tokens === 1);
check('sandbox flag comes from the token response', $ssp->isSandbox());

$valid = true;
foreach ($calls as [$method, $url, $headers, $body]) {
    $h = [];
    foreach ($headers as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $h[$name] = $value;
    }
    $parts = parse_url($url);
    $uri = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    $canonical = implode("\n", ['cid_1', $method, $uri, hash('sha256', (string) $body), $h['X-Timestamp'], $h['X-Nonce'], hash('sha256', substr($h['Authorization'] ?? '', 7))]);
    $valid = $valid && openssl_verify($canonical, base64_decode($h['X-Signature']), $public, OPENSSL_ALGO_SHA256) === 1 && ! isset($h['X-API-Token']);
}
check('every request is signed over what was sent', $valid);

$again = new Solosmartpay\Client($credential, 'https://pay.example.com/v1/', transport: $transport);
$again->getQris('x');
check('a saved token is reused by the next process', $tokens === 1);

$reject = true;
$again->getQris('x');
check('a 401 renews the token once', $tokens === 2);

try {
    new Solosmartpay\Client(['client_id' => 'cid_1'], 'https://pay.example.com/v1');
    check('incomplete credential is refused', false);
} catch (InvalidArgumentException) {
    check('incomplete credential is refused', true);
}

// Optional Merchant ID: sent only on the token exchange, and only when given
$seen = [];
$spy = function (string $method, string $url, array $headers, ?string $body) use (&$seen): array {
    $seen[] = [$url, in_array('X-Merchant-ID: 4', $headers, true), (bool) array_filter($headers, fn ($h) => stripos($h, 'X-Merchant-ID') === 0)];
    return str_ends_with($url, '/access-token')
        ? [200, json_encode(['access_token' => 'ssp_access_x', 'expires_in' => 900, 'sandbox' => false]), '']
        : [200, json_encode(['data' => ['id' => 'x']]), ''];
};
(new Solosmartpay\Client(['client_id' => 'cid_1', 'client_secret' => 'sec', 'private_key' => $private, 'merchant_id' => 4], 'https://pay.example.com/v1', transport: $spy))->getQris('x');
check('merchant id goes with the token call only', $seen[0][1] === true && $seen[1][2] === false);
$seen = [];
(new Solosmartpay\Client(['client_id' => 'cid_1', 'client_secret' => 'sec', 'private_key' => $private], 'https://pay.example.com/v1', transport: $spy))->getQris('x');
check('no merchant id header when not given', $seen[0][2] === false);

exit($fail ? 1 : 0);
