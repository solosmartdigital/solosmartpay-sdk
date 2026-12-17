<?php
/**
 * Minimal Solosmartpay REST client (payments only) on top of the WordPress HTTP API.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SSP_WC_Api
{
    private $base_url;
    private $token;
    private $client_id;
    private $client_secret;
    private $private_key;

    /** A signed credential (client id, secret, RSA private key) wins over the legacy static token. */
    public function __construct($base_url, $token, $client_id = '', $client_secret = '', $private_key = '')
    {
        $this->base_url = self::normalize_base_url($base_url);
        $this->token = (string) $token;
        $this->client_id = (string) $client_id;
        $this->client_secret = (string) $client_secret;
        $this->private_key = (string) $private_key;
    }

    private function is_signed()
    {
        return $this->client_id !== '' && $this->client_secret !== '' && $this->private_key !== '';
    }

    /** "https://host" and "https://host/v1/" both become "https://host/v1". */
    public static function normalize_base_url($url)
    {
        $url = rtrim(trim((string) $url), '/');
        if ($url !== '' && substr($url, -3) !== '/v1') {
            $url .= '/v1';
        }

        return $url;
    }

    /** HTTPS only (the token travels in a header); plain HTTP is accepted for loopback development. */
    public static function is_secure_url($url)
    {
        $parts = wp_parse_url((string) $url);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (strtolower($parts['scheme']) === 'https') {
            return true;
        }

        return strtolower($parts['scheme']) === 'http' && in_array(strtolower($parts['host']), array('localhost', '127.0.0.1', '[::1]', '::1'), true);
    }

    public function is_usable()
    {
        return ($this->is_signed() || $this->token !== '') && self::is_secure_url($this->base_url);
    }

    /** A checkout URL we send the customer to must live on the same host as the API. */
    public function owns_url($url)
    {
        $a = wp_parse_url($this->base_url);
        $b = wp_parse_url((string) $url);

        return ! empty($a['host']) && ! empty($b['host'])
            && strtolower($a['host']) === strtolower($b['host'])
            && in_array(strtolower(isset($b['scheme']) ? $b['scheme'] : ''), array('http', 'https'), true);
    }

    /**
     * POST /v1/payments. `method` "all" lets the customer pick on the Solosmartpay checkout page.
     *
     * @return array|WP_Error invoice data
     */
    public function create_payment($amount, $method, $reference, $idempotency_key, $redirect_url = null)
    {
        $body = array('amount' => (int) $amount, 'method' => $method, 'reference' => (string) $reference);
        if ($redirect_url) {
            $body['redirect_url'] = $redirect_url;
        }

        $res = $this->request('POST', '/payments', $body, $idempotency_key);

        return is_wp_error($res) ? $res : $res['data'];
    }

    /** @return array|WP_Error invoice data */
    public function get_payment($id)
    {
        $res = $this->request('GET', '/payments/' . rawurlencode($id));

        return is_wp_error($res) ? $res : $res['data'];
    }

    /** @return array|WP_Error invoice data */
    public function cancel_payment($id)
    {
        $res = $this->request('DELETE', '/payments/' . rawurlencode($id));

        return is_wp_error($res) ? $res : $res['data'];
    }

    /** @return array|WP_Error decoded JSON body */
    private function request($method, $path, $body = null, $idempotency_key = null)
    {
        $headers = array(
            'Accept' => 'application/json',
            'User-Agent' => 'solosmartpay-woocommerce/' . SSP_WC_VERSION,
        );
        // No redirects: the token header must never follow a redirect to another host.
        $args = array('method' => $method, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'headers' => $headers);
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        if ($idempotency_key) {
            $args['headers']['Idempotency-Key'] = $idempotency_key;
        }

        if (! $this->is_usable()) {
            return new WP_Error('ssp_not_configured', 'Solosmartpay belum dikonfigurasi dengan benar (kredensial kosong atau base URL bukan HTTPS).');
        }

        $url = $this->base_url . $path;
        if (! $this->is_signed()) {
            $args['headers']['X-API-Token'] = $this->token;
        }

        // Second round only after a 401 on a cached token: nothing was done, so fetch a new one.
        for ($round = 1; ; $round++) {
            if ($this->is_signed()) {
                $access = $this->access_token();
                if (is_wp_error($access)) {
                    return $access;
                }
                $signature = $this->signature($method, $url, isset($args['body']) ? $args['body'] : '', $access);
                if (is_wp_error($signature)) {
                    return $signature;
                }
                $args['headers'] = array_merge($args['headers'], $signature, array('Authorization' => 'Bearer ' . $access));
            }

            $response = wp_remote_request($url, $args);
            if (is_wp_error($response)) {
                return $response;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status !== 401 || ! $this->is_signed() || $round > 1) {
                break;
            }
            delete_transient($this->transient());
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);

        if ($status < 200 || $status >= 300 || ! is_array($json)) {
            $message = is_array($json) && isset($json['message']) ? $json['message'] : 'HTTP ' . $status;

            return new WP_Error('ssp_http_' . $status, $message, array(
                'status' => $status,
                'errors' => is_array($json) && isset($json['errors']) ? $json['errors'] : array(),
            ));
        }

        if (! isset($json['data']) || ! is_array($json['data'])) {
            return new WP_Error('ssp_bad_response', 'Respons Solosmartpay tidak berisi data.', array('status' => $status));
        }

        return $json;
    }

    private function transient()
    {
        return 'ssp_wc_access_' . md5($this->base_url . '|' . $this->client_id . '|' . $this->client_secret);
    }

    /** The 15 minute token is shared between page requests: the endpoint allows 20 calls a minute per IP. */
    private function access_token()
    {
        $cached = get_transient($this->transient());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $url = $this->base_url . '/access-token';
        $body = wp_json_encode(array('grant_type' => 'client_credentials', 'client_id' => $this->client_id, 'client_secret' => $this->client_secret));
        $signature = $this->signature('POST', $url, $body, '');
        if (is_wp_error($signature)) {
            return $signature;
        }
        $response = wp_remote_request($url, array(
            'method' => 'POST',
            'timeout' => 20,
            'redirection' => 0,
            'sslverify' => true,
            'body' => $body,
            'headers' => array_merge(array('Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'solosmartpay-woocommerce/' . SSP_WC_VERSION), $signature),
        ));
        if (is_wp_error($response)) {
            return $response;
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || empty($json['access_token'])) {
            return new WP_Error('ssp_http_' . $status, isset($json['message']) ? $json['message'] : 'HTTP ' . $status, array('status' => $status, 'errors' => array()));
        }
        set_transient($this->transient(), (string) $json['access_token'], max(1, (int) (isset($json['expires_in']) ? $json['expires_in'] : 900) - 30));

        return (string) $json['access_token'];
    }

    /** RSA-SHA256 over the exact method, path, body and access token that are sent. */
    private function signature($method, $url, $body, $access)
    {
        $parts = wp_parse_url($url);
        $uri = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = implode("\n", array($this->client_id, $method, $uri, hash('sha256', $body), $timestamp, $nonce, hash('sha256', $access)));
        $key = openssl_pkey_get_private($this->private_key);
        if (! $key || ! openssl_sign($canonical, $signed, $key, OPENSSL_ALGO_SHA256)) {
            return new WP_Error('ssp_bad_key', 'Private key RSA tidak bisa dibaca. Tempel ulang isi private_key.pem.');
        }

        return array('X-Client-ID' => $this->client_id, 'X-Timestamp' => $timestamp, 'X-Nonce' => $nonce, 'X-Signature' => base64_encode($signed));
    }
}
