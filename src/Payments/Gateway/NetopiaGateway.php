<?php

declare(strict_types=1);

namespace BitsHost\UpmvcPayments\Gateway;

use App\Etc\Config\Environment;

/**
 * Netopia Payments API v2 driver (API Key + POS Signature, hosted checkout — no private.key).
 *
 * Configuration via constructor (per-tenant SaaS credentials) or .env:
 *   PAYMENTS_DRIVER=netopia
 *   NETOPIA_POS_SIGNATURE=XXXX-XXXX-XXXX-XXXX-XXXX
 *   NETOPIA_API_KEY=...
 *   NETOPIA_SANDBOX=true
 *   NETOPIA_NOTIFY_URL=https://your-site.tld/api/v1/payments/webhook/netopia
 *   NETOPIA_RETURN_URL=https://your-site.tld/payments/return
 *
 * Optional Composer package `netopia/payment2` enables X.509 JWT IPN verification when
 * NETOPIA_PUBLIC_CERT_PATH is configured.
 */
final class NetopiaGateway implements PaymentGatewayInterface
{
    public const SANDBOX_BASE = 'https://secure.sandbox.netopia-payments.com';
    public const LIVE_BASE    = 'https://secure.netopia-payments.com';

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array{
     *   api_key?:string,
     *   pos_signature?:string,
     *   sandbox?:bool,
     *   notify_url?:string,
     *   return_url?:string,
     *   language?:string
     * } $config
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    public function name(): string
    {
        return 'netopia';
    }

    public function createPayment(array $input): array
    {
        $apiKey       = $this->apiKey();
        $posSignature = $this->posSignature();

        if ($apiKey === '' || $posSignature === '') {
            throw new \RuntimeException('NETOPIA_API_KEY and NETOPIA_POS_SIGNATURE must be configured.');
        }

        $meta        = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        $orderId     = (string) ($meta['order_number'] ?? $meta['order_id'] ?? ('ORD-' . $input['tenant_id'] . '-' . time()));
        $amount      = round(((int) $input['amount_cents']) / 100, 2);
        $currency    = strtoupper((string) ($input['currency'] ?: 'RON'));
        $email       = (string) ($input['customer_email'] ?? 'customer@example.com');
        $description = (string) ($input['description'] ?? ('Order ' . $orderId));
        $returnUrl   = (string) ($input['return_url'] ?? $this->returnUrl());
        $notifyUrl   = $this->notifyUrl();
        $language    = (string) ($this->config['language'] ?? 'ro');

        $payload = [
            'config' => [
                'emailTemplate' => '',
                'notifyUrl'     => $notifyUrl,
                'redirectUrl'   => $returnUrl,
                'language'      => $language,
            ],
            'payment' => [
                'options' => [
                    'installments' => 1,
                    'bonus'        => 0,
                ],
                'instrument' => null,
                'data' => [
                    'BROWSER_USER_AGENT' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'upMVC-Payments'), 0, 255),
                    'IP_ADDRESS'         => (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                ],
            ],
            'order' => [
                'ntpID'        => '',
                'posSignature' => $posSignature,
                'dateTime'     => date('c'),
                'description'  => $description,
                'orderID'      => $orderId,
                'amount'       => $amount,
                'currency'     => $currency,
                'billing'      => [
                    'email'      => $email,
                    'phone'      => (string) ($meta['customer_phone'] ?? '0700000000'),
                    'firstName'  => (string) ($meta['first_name'] ?? 'Customer'),
                    'lastName'   => (string) ($meta['last_name'] ?? 'Shop'),
                    'city'       => (string) ($meta['city'] ?? 'Bucharest'),
                    'country'    => 642,
                    'state'      => (string) ($meta['state'] ?? 'Bucharest'),
                    'postalCode' => (string) ($meta['postal_code'] ?? '000000'),
                    'details'    => (string) ($meta['address'] ?? '-'),
                ],
                'products' => [[
                    'name'     => $description,
                    'code'     => $orderId,
                    'category' => 'General',
                    'price'    => $amount,
                    'vat'      => 0,
                ]],
                'installments' => [
                    'selected'  => 1,
                    'available' => [0],
                ],
                'data' => [
                    'tenant_id' => (string) $input['tenant_id'],
                ],
            ],
        ];

        $endpoint = $this->baseUrl() . '/payment/card/start';
        $decoded  = $this->postJson($endpoint, $apiKey, $payload);

        $paymentBlock = is_array($decoded['payment'] ?? null) ? $decoded['payment'] : [];
        $ntpId        = (string) ($paymentBlock['ntpID'] ?? $paymentBlock['ntpId'] ?? '');
        $paymentUrl   = (string) (
            $paymentBlock['paymentURL']
            ?? $paymentBlock['paymentUrl']
            ?? ($decoded['customerAction']['url'] ?? '')
        );

        if ($paymentUrl === '') {
            $errMsg = (string) ($decoded['error']['message'] ?? $decoded['message'] ?? 'Netopia v2 payment start failed.');
            throw new \RuntimeException($errMsg);
        }

        return [
            'status'        => 'requires_action',
            'provider_ref'  => $ntpId !== '' ? $ntpId : $orderId,
            'client_secret' => $paymentUrl,
            'raw'           => [
                'driver'      => 'netopia',
                'sandbox'     => $this->isSandbox(),
                'ntp_id'      => $ntpId,
                'order_id'    => $orderId,
                'payment_url' => $paymentUrl,
            ],
        ];
    }

    public function retrievePayment(string $providerRef): array
    {
        $apiKey       = $this->apiKey();
        $posSignature = $this->posSignature();

        if ($apiKey === '' || $posSignature === '') {
            throw new \RuntimeException('NETOPIA_API_KEY and NETOPIA_POS_SIGNATURE must be configured.');
        }

        $endpoint = $this->baseUrl() . '/operation/status';
        $decoded  = $this->postJson($endpoint, $apiKey, [
            'posID' => $posSignature,
            'ntpID' => $providerRef,
        ]);

        $code = (int) ($decoded['payment']['status'] ?? $decoded['status'] ?? 0);

        return [
            'status'       => self::mapNetopiaStatus($code),
            'provider_ref' => $providerRef,
            'raw'          => $decoded,
        ];
    }

    public function parseWebhook(string $payload, array $headers): ?array
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }

        $payment = is_array($decoded['payment'] ?? null) ? $decoded['payment'] : [];
        $order   = is_array($decoded['order'] ?? null) ? $decoded['order'] : [];
        $code    = (int) ($payment['status'] ?? $decoded['status'] ?? 0);
        $ntpId   = (string) ($payment['ntpID'] ?? $payment['ntpId'] ?? '');
        $orderId = (string) ($order['orderID'] ?? $order['orderId'] ?? '');

        if ($ntpId === '' && $orderId === '') {
            return null;
        }

        $status = self::mapNetopiaStatus($code);
        $ref    = $ntpId !== '' ? $ntpId : $orderId;

        $rawAmount = $payment['amount'] ?? $order['amount'] ?? null;
        $amountCents = (is_numeric($rawAmount) && (float) $rawAmount > 0)
            ? (int) round(((float) $rawAmount) * 100)
            : null;
        $rawCurrency = $payment['currency'] ?? $order['currency'] ?? null;
        $currency    = (is_string($rawCurrency) && trim($rawCurrency) !== '')
            ? strtoupper(trim($rawCurrency))
            : null;

        return [
            'event'        => 'netopia.ipn.' . $status,
            'event_id'     => 'netopia:' . $ref . ':' . $code,
            'provider_ref' => $ref,
            'status'       => $status,
            'amount_cents' => $amountCents,
            'currency'     => $currency,
            'raw'          => $decoded,
        ];
    }

    /**
     * Map Netopia API v2 numeric payment status codes to normalized statuses.
     * 3 = paid/confirmed, 5 = pending/processing, 12 = rejected/failed, 15 = 3DS required.
     */
    public static function mapNetopiaStatus(int $code): string
    {
        return match ($code) {
            3       => 'succeeded',
            5       => 'processing',
            12      => 'failed',
            15      => 'requires_action',
            default => 'pending',
        };
    }

    public function isSandbox(): bool
    {
        if (array_key_exists('sandbox', $this->config)) {
            return (bool) $this->config['sandbox'];
        }
        $raw = strtolower((string) ($this->env('NETOPIA_SANDBOX') ?? 'true'));
        return !in_array($raw, ['0', 'false', 'no', 'off'], true);
    }

    public function baseUrl(): string
    {
        return $this->isSandbox() ? self::SANDBOX_BASE : self::LIVE_BASE;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function postJson(string $url, string $apiKey, array $body): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('cURL extension is required for NetopiaGateway.');
        }

        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode Netopia request payload.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for Netopia.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: ' . $apiKey,
            ],
        ]);

        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('Netopia HTTP request failed: ' . $err);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid JSON response from Netopia API v2.');
        }

        return $decoded;
    }

    private function apiKey(): string
    {
        if (!empty($this->config['api_key'])) {
            return trim((string) $this->config['api_key']);
        }
        return (string) ($this->env('NETOPIA_API_KEY') ?? '');
    }

    private function posSignature(): string
    {
        if (!empty($this->config['pos_signature'])) {
            return trim((string) $this->config['pos_signature']);
        }
        return (string) ($this->env('NETOPIA_POS_SIGNATURE') ?? '');
    }

    private function notifyUrl(): string
    {
        if (!empty($this->config['notify_url'])) {
            return trim((string) $this->config['notify_url']);
        }
        return (string) ($this->env('NETOPIA_NOTIFY_URL') ?? '');
    }

    private function returnUrl(): string
    {
        if (!empty($this->config['return_url'])) {
            return trim((string) $this->config['return_url']);
        }
        return (string) ($this->env('NETOPIA_RETURN_URL') ?? '');
    }

    private function env(string $key): ?string
    {
        $v = (string) (
            getenv($key)
            ?: ($_ENV[$key] ?? '')
            ?: (class_exists(Environment::class) ? (string) Environment::get($key, '') : '')
        );
        $v = trim($v);
        return $v === '' ? null : $v;
    }
}
