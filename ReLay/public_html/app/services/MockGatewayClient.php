<?php
/** MockGateway could not be reached or gave an unexpected answer (HTTP 502). */
class GatewayException extends RuntimeException
{
}

/** MockGateway does not know that payment id (HTTP 404 of verify). */
class GatewayNotFoundException extends GatewayException
{
}

/**
 * MockGatewayClient — the two MockGateway calls of WP1: init (new payment and
 * its URL) and verify (how it ended). Default template: {base_url}/init and
 * /verify/{id}; Mollie template: /v2/payments. The secret key stays in config.php.
 */
class MockGatewayClient
{
    private string $baseUrl;
    private string $secretKey;
    private int $timeout;
    private ?string $caBundle;
    private bool $amountInCents;
    private string $api;
    private ?string $returnUrl;

    public function __construct(array $config)
    {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $this->secretKey = (string) ($config['secret_key'] ?? '');
        $this->timeout = (int) ($config['timeout'] ?? 15);
        $this->caBundle = $config['ca_bundle'] ?? null;
        $this->amountInCents = !empty($config['amount_in_cents']);
        $this->api = (string) ($config['api'] ?? (strpos($this->baseUrl, '/api/base/mollie') !== false ? 'mollie' : 'default'));
        $this->returnUrl = $config['return_url'] ?? null;
        if ($this->baseUrl === '' || $this->secretKey === '') {
            throw new GatewayException('MockGateway is not configured (base_url / secret_key in app/config/config.php).');
        }
    }

    /** Starts a payment ($amount in euros, e.g. 5.34). */
    public function init(float $amount, string $currency, string $description = 'Relay payment'): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('The amount must be greater than 0.');
        }
        if ($this->api === 'mollie') {
            $request = [
                'amount'      => ['value' => number_format($amount, 2, '.', ''), 'currency' => strtoupper($currency)],
                'description' => $description,
            ];
            if ($this->returnUrl) {
                $request['redirectUrl'] = $this->returnUrl;
            }
            $body = $this->request('POST', '/v2/payments', $request);
        } else {
            $body = $this->request('POST', '/init', [
                'amount'   => $this->amountInCents ? (int) round($amount * 100) : round($amount, 2),
                'currency' => strtoupper($currency),
            ]);
        }

        $id = self::first($body, ['payment_id', 'id', 'reference', 'data.payment_id', 'data.id']);
        $url = self::first($body, ['payment_url', '_links.checkout.href', 'url', 'checkout_url', 'redirect_url', 'hosted_url',
                                   'next_action.redirect_to_url.url', 'data.payment_url', 'data.url']);
        if ($id === null || $url === null || !preg_match('#^https?://#i', $url)) {
            throw new GatewayException('MockGateway did not send a payment id and URL.');
        }
        return ['payment_id' => $id, 'payment_url' => $url];
    }

    /** How the payment ended: pending | succeeded | failed | cancelled. */
    public function verify(string $gatewayPaymentId): array
    {
        $path = $this->api === 'mollie' ? '/v2/payments/' : '/verify/';
        $body = $this->request('GET', $path . rawurlencode($gatewayPaymentId));
        // Stripe-like templates also send payment_status; paid wins, otherwise the first final status
        $raw = [];
        foreach (['payment_status', 'status', 'data.status'] as $key) {
            $value = self::first($body, [$key]);
            if ($value !== null) {
                $raw[] = $value;
            }
        }
        $found = array_map([self::class, 'normaliseStatus'], $raw);
        $final = array_values(array_diff($found, ['pending']));
        $status = in_array('succeeded', $found, true) ? 'succeeded' : ($final[0] ?? 'pending');
        return [
            'status'         => $status,
            'gateway_status' => $raw ? implode('/', $raw) : null,
            'amount'         => self::first($body, ['amount', 'amount.value', 'amount_total', 'data.amount']),
            'currency'       => self::first($body, ['currency', 'amount.currency', 'data.currency']),
        ];
    }

    /** Status of the gateway → status of the payments table. */
    public static function normaliseStatus(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        if (in_array($s, ['succeeded', 'success', 'successful', 'paid', 'complete', 'completed',
                          'captured', 'approved', 'authorized'], true)) {
            return 'succeeded';
        }
        if (in_array($s, ['failed', 'failure', 'declined', 'error', 'rejected', 'requires_payment_method'], true)) {
            return 'failed';
        }
        if (in_array($s, ['cancelled', 'canceled', 'expired', 'voided', 'void', 'abandoned'], true)) {
            return 'cancelled';
        }
        return 'pending';
    }

    private function request(string $method, string $path, ?array $json = null): array
    {
        if (!function_exists('curl_init')) {
            throw new GatewayException('The PHP curl extension is off (php.ini: extension=curl).');
        }
        $ch = curl_init($this->baseUrl . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->secretKey];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
        ];
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($json);
        }
        if ($this->caBundle) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new GatewayException('Could not reach MockGateway: ' . $error);
        }
        $body = json_decode((string) $raw, true);
        if ($status === 404) {
            throw new GatewayNotFoundException('MockGateway does not know this payment.');
        }
        if ($status < 200 || $status >= 300 || !is_array($body)) {
            $message = is_array($body) ? (self::first($body, ['message', 'error.message', 'error', 'detail', 'title']) ?? '') : '';
            throw new GatewayException(trim("MockGateway answered HTTP $status. $message"));
        }
        return $body;
    }

    /** First non-empty value among the keys ("a.b" = nested). */
    private static function first(array $body, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $body;
            foreach (explode('.', $key) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    $value = null;
                    break;
                }
                $value = $value[$part];
            }
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }
        return null;
    }
}
