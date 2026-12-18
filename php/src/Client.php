<?php

namespace Solosmartpay;

use Solosmartpay\Resources\PaymentMethods;
use Solosmartpay\Resources\Payments;
use Solosmartpay\Resources\Qris;
use Solosmartpay\Resources\Sandbox;

/**
 * Solosmartpay API client.
 *
 *   $ssp = new Solosmartpay\Client(getenv('SOLOSMARTPAY_TOKEN'), 'https://your-solosmartpay-domain/v1');
 *
 *   $qris = $ssp->qris->create(50000, 'order-123-create', 'ORDER-123');   // Models\Qris
 *   $qris = $ssp->qris->waitUntilReady($qris);                            // embedUrl / qrisImage filled
 *
 *   $bill = $ssp->payments->create(150000, 'BR', 'order-124-create');     // Models\Payment
 *   $methods = $ssp->methods->all();                                      // Models\PaymentMethod[]
 *
 * Signed credential (Dashboard > Integrasi API), the way new stores connect:
 *
 *   $ssp = new Solosmartpay\Client([
 *       'client_id' => getenv('SSP_CLIENT_ID'),
 *       'client_secret' => getenv('SSP_CLIENT_SECRET'),
 *       'private_key' => file_get_contents(getenv('SSP_PRIVATE_KEY_PATH')),
 *       'merchant_id' => 4,   // optional: the store's Merchant ID, narrows the credential lookup
 *       // share the 15 minute token between PHP requests (the token endpoint allows 20 calls a minute per IP):
 *       'load' => fn () => $cache->get('ssp'),
 *       'save' => fn (array $token, int $ttl) => $cache->set('ssp', $token, $ttl),
 *   ], 'https://your-solosmartpay-domain/v1');
 *
 * Testing: a token starting with ssp_test_ is a sandbox token. It creates test payments only (no money, no KYC) and
 * `$ssp->sandbox->pay($qris)` decides how one ends. `$ssp->isSandbox()` tells which kind of token this client holds.
 *
 * Keep the token on your server: never ship it to browsers or mobile apps.
 * The older array-returning helpers (createQris(), getQris(), ...) still work.
 */
class Client
{
    public const VERSION = '1.4.0';

    public readonly Qris $qris;

    public readonly Payments $payments;

    public readonly PaymentMethods $methods;

    public readonly Sandbox $sandbox;

    private string $baseUrl;

    private string $token = '';

    /** @var array<string, mixed>|null client_id, client_secret, private_key, optional load/save */
    private ?array $credential = null;

    /** @var array{token: string, sandbox: bool, until: int}|null */
    private ?array $access = null;

    /** @var (callable(string, string, array<int, string>, ?string): array{0: int, 1: string|false, 2: string})|null */
    private $transport;

    /**
     * @param (callable(string $method, string $url, array<int, string> $headers, ?string $body): array{0: int, 1: string|false, 2: string})|null $transport
     *        Replace the HTTP layer (tests, custom HTTP client). Return [status, body, error]. Default: cURL.
     */
    public function __construct(
        string|array $token,
        string $baseUrl,
        private int $timeout = 20,
        private int $maxRetries = 2,
        ?callable $transport = null,
    ) {
        if (is_array($token)) {
            foreach (['client_id', 'client_secret', 'private_key'] as $key) {
                if (empty($token[$key])) {
                    throw new \InvalidArgumentException('client_id, client_secret, dan private_key wajib diisi.');
                }
            }
            $this->credential = $token;
        } elseif (str_starts_with($token, 'ssp_')) {
            $this->token = $token;
        } else {
            throw new \InvalidArgumentException('Isi array kredensial (client_id, client_secret, private_key) atau token lama berawalan "ssp_".');
        }
        $parts = parse_url($baseUrl);
        // Credentials and signatures travel in every request: never over plain http, except to this machine for local dev.
        if (! is_array($parts) || empty($parts['host']) || ! (($parts['scheme'] ?? '') === 'https'
            || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) {
            throw new \InvalidArgumentException('baseUrl harus memakai https:// (http hanya untuk localhost).');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport;
        $this->qris = new Qris($this);
        $this->payments = new Payments($this);
        $this->methods = new PaymentMethods($this);
        $this->sandbox = new Sandbox($this);
    }

    /** True for a sandbox credential: its payments are test payments and never move money. */
    public function isSandbox(): bool
    {
        if ($this->credential === null) {
            return str_starts_with($this->token, 'ssp_test_');
        }
        $this->accessToken();

        return $this->access['sandbox'];
    }

    /** Create and queue a QRIS invoice for provisioning. */
    public function createQris(int $amount, string $idempotencyKey, ?string $reference = null, ?string $redirectUrl = null): array
    {
        return $this->request('POST', '/qris', array_filter(['amount' => $amount, 'reference' => $reference, 'redirect_url' => $redirectUrl], fn ($v) => $v !== null), $idempotencyKey, true);
    }

    public function getQris(string $id): array
    {
        return $this->request('GET', '/qris/'.rawurlencode($id));
    }

    /** Cancel a pending QRIS invoice (idempotent; 409 once paid or expired). */
    public function cancelQris(string $id): array
    {
        return $this->request('DELETE', '/qris/'.rawurlencode($id));
    }

    /** Bank VA / e-wallet methods enabled for your store, with their fees. */
    public function paymentMethods(): array
    {
        return $this->request('GET', '/payment-methods');
    }

    /** Queue a bank VA / e-wallet bill for provisioning. */
    public function createPayment(int $amount, string $method, string $idempotencyKey, ?string $reference = null, ?string $redirectUrl = null): array
    {
        return $this->request('POST', '/payments', array_filter(['amount' => $amount, 'method' => $method, 'reference' => $reference, 'redirect_url' => $redirectUrl], fn ($v) => $v !== null), $idempotencyKey, true);
    }

    public function getPayment(string $id): array
    {
        return $this->request('GET', '/payments/'.rawurlencode($id));
    }

    /** Cancel a pending bank VA / e-wallet bill (idempotent; 409 once paid or expired). */
    public function cancelPayment(string $id): array
    {
        return $this->request('DELETE', '/payments/'.rawurlencode($id));
    }

    /**
     * Low-level call used by the resource classes.
     * Retries network errors, 429 and 5xx only when the request is safe to repeat.
     *
     * @internal
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null, bool $preserveEnvelope = false): array
    {
        $retryable = in_array($method, ['GET', 'DELETE'], true) || ($idempotencyKey !== null && $idempotencyKey !== '');
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            ...($idempotencyKey ? ['Idempotency-Key: '.$idempotencyKey] : []),
            'User-Agent: solosmartpay-php/'.self::VERSION,
        ];
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR);
        $url = $this->baseUrl.$path;
        $attempt = 0;
        $renewed = false;

        while (true) {
            $attempt++;
            // Signed per attempt: a nonce is accepted once.
            $access = $this->credential === null ? null : $this->accessToken();
            $auth = $access === null
                ? ['X-API-Token: '.$this->token]
                : ['Authorization: Bearer '.$access, ...$this->signature($method, $url, $payload ?? '', $access)];
            [$status, $raw, $error] = $this->send($method, $url, [...$headers, ...$auth], $payload);

            // A 401 means nothing was done: the server may have dropped the token early, so fetch a new one once.
            if ($status === 401 && $access !== null && ! $renewed) {
                $renewed = true;
                $this->access = ['token' => '', 'sandbox' => false, 'until' => 0];
                $attempt--;

                continue;
            }

            $transient = $raw === false || $status === 429 || $status >= 500;
            if ($transient && $retryable && $attempt <= $this->maxRetries) {
                usleep((int) (250_000 * 2 ** ($attempt - 1)));

                continue;
            }

            if ($raw === false) {
                throw new SolosmartpayException('Tidak bisa terhubung ke Solosmartpay: '.$error);
            }

            $json = json_decode($raw, true);
            if ($status < 200 || $status >= 300) {
                throw new SolosmartpayException($json['message'] ?? "HTTP {$status}", $status, $json['errors'] ?? []);
            }

            return $preserveEnvelope ? $json : ($json['data'] ?? $json);
        }
    }

    private function accessToken(): string
    {
        if ($this->access === null && isset($this->credential['load'])) {
            $this->access = ($this->credential['load'])() ?: null;
        }
        if ($this->access !== null && time() < $this->access['until']) {
            return $this->access['token'];
        }

        $url = $this->baseUrl.'/access-token';
        $payload = json_encode(['grant_type' => 'client_credentials', 'client_id' => $this->credential['client_id'], 'client_secret' => $this->credential['client_secret']], JSON_THROW_ON_ERROR);
        [$status, $raw, $error] = $this->send('POST', $url, [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: solosmartpay-php/'.self::VERSION,
            // Optional: narrows the credential lookup to one store (Merchant ID). It is not signed and not required.
            ...(empty($this->credential['merchant_id']) ? [] : ['X-Merchant-ID: '.(int) $this->credential['merchant_id']]),
            ...$this->signature('POST', $url, $payload, ''),
        ], $payload);
        if ($raw === false) {
            throw new SolosmartpayException('Tidak bisa terhubung ke Solosmartpay: '.$error);
        }
        $json = json_decode($raw, true);
        if ($status < 200 || $status >= 300 || empty($json['access_token'])) {
            throw new SolosmartpayException($json['message'] ?? "HTTP {$status}", $status, $json['errors'] ?? []);
        }

        $ttl = max(0, (int) ($json['expires_in'] ?? 900) - 30);
        $this->access = ['token' => (string) $json['access_token'], 'sandbox' => ($json['sandbox'] ?? false) === true, 'until' => time() + $ttl];
        if (isset($this->credential['save'])) {
            ($this->credential['save'])($this->access, $ttl);
        }

        return $this->access['token'];
    }

    /** RSA-SHA256 over the exact method, path, body and access token that are sent. @return list<string> */
    private function signature(string $method, string $url, string $payload, string $access): array
    {
        $parts = parse_url($url);
        $uri = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = implode("\n", [$this->credential['client_id'], $method, $uri, hash('sha256', $payload), $timestamp, $nonce, hash('sha256', $access)]);
        if (! openssl_sign($canonical, $signature, $this->credential['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new SolosmartpayException('Private key RSA tidak bisa dipakai.');
        }

        return ['X-Client-ID: '.$this->credential['client_id'], 'X-Timestamp: '.$timestamp, 'X-Nonce: '.$nonce, 'X-Signature: '.base64_encode($signature)];
    }

    /** @return array{0: int, 1: string|false, 2: string} */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $payload);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, // a redirect would carry the signed headers elsewhere
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [$status, $raw, $error];
    }
}
