# Solosmartpay PHP SDK

PHP ≥ 8.1, no dependencies besides `ext-curl`. Works in plain PHP and Laravel.

```bash
composer require solosmartpay/solosmartpay-php
```

## Credentials

Client ID is your account ID (shown under the dashboard logo and in Integrasi API), the same for all your stores. Client Secret and the key pair belong to one credential, which belongs to one store (its Merchant ID is shown next to the Client ID).

Upload your RSA public key in Dashboard > Integrasi API, allow your server's outgoing IP, then:

```php
$ssp = new Solosmartpay\Client([
    'client_id' => getenv('SSP_CLIENT_ID'),
    'client_secret' => getenv('SSP_CLIENT_SECRET'),
    'private_key' => file_get_contents(getenv('SSP_PRIVATE_KEY_PATH')),
    'merchant_id' => 4,   // optional: your store's Merchant ID; narrows the credential lookup (Node: merchantId, Python: merchant_id, Go: WithMerchantID)
    // Optional but recommended: share the 15 minute token between requests (20 token calls a minute per IP).
    'load' => fn () => Cache::get('ssp-token'),
    'save' => fn (array $token, int $ttl) => Cache::put('ssp-token', $token, $ttl),
], 'https://YOUR-SOLOSMARTPAY-DOMAIN/v1');
```

A string token (`new Client('ssp_…', $baseUrl)`) still works for older stores.

## Create, wait, show

```php
use Solosmartpay\Client;
use Solosmartpay\SolosmartpayException;

$ssp = new Client(getenv('SOLOSMARTPAY_TOKEN'), 'https://YOUR-SOLOSMARTPAY-DOMAIN/v1');

try {
    $qris = $ssp->qris->create(50000, 'order-123-create', 'ORDER-123');   // Models\Qris
    $qris = $ssp->qris->waitUntilReady($qris);                            // polls until checkout is available

    $qris->totalAmount;   // the exact amount to pay (no unique code)
    $qris->embedUrl;      // give this to the browser: openCheckout(embedUrl)
    $qris->qrisImage;     // PNG data URI for a custom UI
    $qris->expiresAt;     // DateTimeImmutable
} catch (SolosmartpayException $e) {
    error_log($e->status.' '.$e->getMessage());
}
```

Same flow for virtual account, e-wallet, and retail:

```php
$method = $ssp->methods->find('BR');                 // ?Models\PaymentMethod
$method?->accepts(150000);                           // inside the method's limits?

$bill = $ssp->payments->create(150000, 'BR', 'order-124-create', 'ORDER-124');   // or 'all' to let the customer choose
$bill = $ssp->payments->waitUntilReady($bill);

$ssp->methods->all(PaymentMethod::GROUP_EWALLET);    // list one group
$ssp->qris->cancel($qris->id);                       // while still pending
```

| Class | What it is |
|---|---|
| `Client` | `->qris`, `->payments`, `->methods` |
| `Models\Invoice` | shared fields: `id`, `reference`, `status`, `provisioningStatus`, `amount`, `uniqueCode`, `totalAmount`, `fee`, `netAmount`, `expiresAt`, `paidAt`, `checkoutUrl`, `embedUrl`, `statusUrl`, and `isPending()`, `isPaid()`, `isExpired()`, `isCancelled()`, `isReady()` |
| `Models\Qris` | adds `qrisString`, `qrisImage` |
| `Models\Payment` | adds `paymentUrl` (null for virtual accounts) |
| `Models\PaymentMethod` | `code`, `name`, `group`, `feeType`, `fee`, `minAmount`, `maxAmount`, `accepts()` |
| `Models\WebhookEvent` | `id`, `type`, `data` (an `Invoice`), `isPaid()` |

Every model keeps the untouched API payload in `->raw` / `toArray()`.

## Webhook

```php
use Solosmartpay\Webhook;
use Solosmartpay\SolosmartpayException;

try {
    $event = Webhook::parse(
        file_get_contents('php://input'),
        $_SERVER['HTTP_X_SOLOSMARTPAY_SIGNATURE'] ?? '',
        $_SERVER['HTTP_X_SOLOSMARTPAY_TIMESTAMP'] ?? '',
        getenv('SOLOSMARTPAY_WEBHOOK_SECRET'),
    );
} catch (SolosmartpayException) {
    http_response_code(401);
    exit;
}

if ($event->isPaid()) {
    // match $event->data->reference and $event->data->amount to your order; dedupe on $event->id
}
http_response_code(200);
```

`Webhook::verify()` takes the same arguments and returns the decoded array.

## Sandbox

A token starting with `ssp_test_` is a **sandbox token**: it creates test payments only (no money, no KYC, nothing reaches your balance or reports). Same endpoints, limits and response shape as production.

```php
$ssp = new Solosmartpay\Client(getenv('SOLOSMARTPAY_SANDBOX_TOKEN'), 'https://your-domain/v1');
$ssp->isSandbox();                              // true

$qris = $ssp->qris->create(50000, 'order-1-create', 'ORDER-1');
$qris->isSandbox();                             // true

$ssp->sandbox->pay($qris);                      // payment.paid goes to your webhook, flagged sandbox
$ssp->sandbox->fail($qris);                     // invoice.failed
$ssp->sandbox->expire($qris);                   // invoice.expired
```

`$ssp->sandbox` throws with a live token. Webhooks carry `sandbox: true`: check `$event->isSandbox()` and never mark a real order paid from one.

## Notes

- Creation returns `202`; use `waitUntilReady()` (or poll `$qris->statusUrl`) before showing the checkout. Reuse an idempotency key only with the same request body.
- The 1.0/1.1 helpers (`createQris()`, `getQris()`, `cancelQris()`, `createPayment()`, `getPayment()`, `cancelPayment()`, `paymentMethods()`) still return raw arrays.
- Tests without network: `new Client($token, $baseUrl, transport: fn ($method, $url, $headers, $body) => [200, $json, ''])`, then run `php tests/run.php`.
- A complete Laravel example (controller, routes, Vite entry) is in [`../node/examples/laravel`](../node/examples/laravel).
