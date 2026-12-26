<?php

namespace App\Modules\Api\Modules\Payments;

use App\Etc\Events;
use BitsHost\UpmvcPayments\Gateway\GatewayResolver;
use BitsHost\UpmvcPayments\Gateway\RefundableGatewayInterface;
use BitsHost\UpmvcPayments\PaymentRecord;
use BitsHost\UpmvcPayments\WebhookProcessor;
use BitsHost\UpmvcSaas\Http\SaasApiController;

/**
 * Thin payments API — create / show intents for the JWT tenant.
 * Pricing and “what to charge for” stay in the product app.
 *
 * Status overrides (PATCH) are platform_admin-only and offline drivers only.
 */
class Controller extends SaasApiController
{
    /** @var list<string> */
    private const OFFLINE_DRIVERS = ['manual', 'cash', 'bank_transfer'];

    public function create(): void
    {
        $body = $this->requireFields(['amount_cents', 'currency']);

        $tenantId = (int) ($this->user['tenant_id'] ?? 0);
        if ($tenantId < 1) {
            $this->error('Tenant context required', 403);
            return;
        }

        $role = (string) ($this->user['role'] ?? '');
        if (!in_array($role, ['tenant_owner', 'platform_admin'], true)) {
            $this->error('Forbidden', 403);
            return;
        }

        $amount = (int) $body['amount_cents'];
        if ($amount < 1) {
            $this->error('amount_cents must be >= 1', 422);
            return;
        }

        $currency = strtoupper((string) $body['currency']);
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $this->error('currency must be ISO-4217 (3 letters)', 422);
            return;
        }

        $idempotencyKey = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($body['idempotency_key'] ?? '')));
        if ($idempotencyKey !== '') {
            $existing = PaymentRecord::findByIdempotencyKey($tenantId, $idempotencyKey);
            if ($existing !== null) {
                $this->success([
                    'id'           => (int) $existing['id'],
                    'status'       => (string) $existing['status'],
                    'provider_ref' => $existing['provider_ref'] ?? null,
                    'driver'       => (string) $existing['driver'],
                    'idempotent'   => true,
                ], 'Payment already created', 200);
                return;
            }
        }

        $driverName = isset($body['driver']) ? (string) $body['driver'] : null;

        try {
            $gateway = GatewayResolver::driver($driverName !== '' ? $driverName : null);
            $result = $gateway->createPayment([
                'tenant_id'      => $tenantId,
                'amount_cents'   => $amount,
                'currency'       => $currency,
                'description'    => isset($body['description']) ? (string) $body['description'] : null,
                'metadata'       => is_array($body['metadata'] ?? null) ? $body['metadata'] : [],
                'customer_email' => isset($body['customer_email']) ? (string) $body['customer_email'] : null,
            ]);
        } catch (\Throwable $e) {
            error_log('Payments create driver error: ' . $e->getMessage());
            $this->error('Payment gateway unavailable', 503);
            return;
        }

        $id = PaymentRecord::create([
            'tenant_id'       => $tenantId,
            'amount_cents'    => $amount,
            'currency'        => $currency,
            'driver'          => $gateway->name(),
            'status'          => (string) ($result['status'] ?? 'pending'),
            'provider_ref'    => $result['provider_ref'] ?? null,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            'description'     => isset($body['description']) ? (string) $body['description'] : null,
            'metadata'        => is_array($body['metadata'] ?? null) ? $body['metadata'] : null,
        ]);

        $out = [
            'id'            => $id,
            'status'        => $result['status'] ?? 'pending',
            'provider_ref'  => $result['provider_ref'] ?? null,
            'client_secret' => $result['client_secret'] ?? null,
            'driver'        => $gateway->name(),
        ];
        if (is_array($result['raw'] ?? null)) {
            $raw  = $result['raw'];
            $bank = is_array($raw['bank'] ?? null) ? $raw['bank'] : [];
            foreach (['iban', 'bic', 'beneficiary', 'bank_name'] as $k) {
                $v = $bank[$k] ?? $raw[$k] ?? null;
                if (is_scalar($v) && (string) $v !== '') {
                    $out[$k] = $v;
                }
            }
            if (isset($raw['instructions']) && is_scalar($raw['instructions'])) {
                $out['instructions'] = $raw['instructions'];
            }
        }

        $this->success($out, 'Payment created', 201);
    }

    public function show(int $id): void
    {
        $tenantId = (int) ($this->user['tenant_id'] ?? 0);
        $role     = (string) ($this->user['role'] ?? '');

        if ($role === 'platform_admin') {
            $row = PaymentRecord::find($id);
            if ($row === null) {
                $this->error('Not found', 404);
                return;
            }
            $this->success(['payment' => $row]);
            return;
        }

        if ($tenantId < 1) {
            $this->error('Tenant context required', 403);
            return;
        }

        $row = PaymentRecord::findForTenant($tenantId, $id);
        if ($row === null) {
            $this->error('Not found', 404);
            return;
        }

        $this->success(['payment' => $row]);
    }

    /**
     * Mark offline payments (cash / bank_transfer / manual) as paid or canceled.
     * platform_admin only. Online drivers (stripe / netopia / paypal) must use webhooks.
     */
    public function updateStatus(int $id): void
    {
        $role = (string) ($this->user['role'] ?? '');
        if ($role !== 'platform_admin') {
            $this->error('Forbidden', 403);
            return;
        }

        $body = $this->requireFields(['status']);
        $status = strtolower((string) $body['status']);
        $allowed = ['pending', 'succeeded', 'failed', 'canceled', 'refunded'];
        if (!in_array($status, $allowed, true)) {
            $this->error('Invalid status', 422);
            return;
        }

        $row = PaymentRecord::find($id);
        if ($row === null) {
            $this->error('Not found', 404);
            return;
        }

        $driver = strtolower((string) ($row['driver'] ?? ''));
        if (!in_array($driver, self::OFFLINE_DRIVERS, true)) {
            $this->error('Status override not allowed for online drivers — use provider webhooks', 409);
            return;
        }

        $tenantId = (int) ($row['tenant_id'] ?? 0);
        if ($tenantId < 1) {
            $this->error('Payment missing tenant', 422);
            return;
        }

        if (!PaymentRecord::updateStatus($tenantId, $id, $status)) {
            $this->error('Update failed', 500);
            return;
        }

        $fresh = PaymentRecord::find($id);
        $this->success(['payment' => $fresh]);
    }

    public function refund(int $id): void
    {
        $role = (string) ($this->user['role'] ?? '');
        if (!in_array($role, ['platform_admin', 'tenant_owner'], true)) {
            $this->error('Forbidden', 403);
            return;
        }

        if ($role === 'platform_admin') {
            $row = PaymentRecord::find($id);
        } else {
            $tenantId = (int) ($this->user['tenant_id'] ?? 0);
            if ($tenantId < 1) {
                $this->error('Tenant context required', 403);
                return;
            }
            $row = PaymentRecord::findForTenant($tenantId, $id);
        }

        if ($row === null) {
            $this->error('Not found', 404);
            return;
        }

        if (strtolower((string) ($row['status'] ?? '')) !== 'succeeded') {
            $this->error('Only succeeded payments can be refunded', 409);
            return;
        }

        $body = $this->getJsonBody();
        $amountCents = isset($body['amount_cents']) && is_numeric($body['amount_cents'])
            ? (int) $body['amount_cents']
            : null;
        $totalCents     = (int) ($row['amount_cents'] ?? 0);
        $alreadyRefund  = (int) ($row['refunded_cents'] ?? 0);
        $remainingCents = max(0, $totalCents - $alreadyRefund);

        if ($amountCents !== null && ($amountCents < 1 || $amountCents > $remainingCents)) {
            $this->error('Invalid refund amount_cents', 422);
            return;
        }
        $refundAmount = $amountCents ?? $remainingCents;
        if ($refundAmount < 1) {
            $this->error('Payment already fully refunded', 409);
            return;
        }

        $reason = isset($body['reason']) && is_string($body['reason']) ? trim($body['reason']) : null;
        $driver = (string) ($row['driver'] ?? 'manual');
        $providerRef = (string) ($row['provider_ref'] ?? '');

        try {
            $gateway = GatewayResolver::driver($driver);
            if (!$gateway instanceof RefundableGatewayInterface) {
                $this->error('Gateway does not support refunds', 409);
                return;
            }
            $res = $gateway->refundPayment($providerRef, $refundAmount, $reason);
        } catch (\Throwable $e) {
            error_log('Payments refund driver error: ' . $e->getMessage());
            $this->error('Payment gateway unavailable', 503);
            return;
        }

        $rowTenantId  = (int) ($row['tenant_id'] ?? 0);
        $appliedCents = isset($res['refunded_cents']) ? (int) $res['refunded_cents'] : $refundAmount;
        $nextStatus   = ($alreadyRefund + $appliedCents) >= $totalCents ? 'refunded' : 'succeeded';
        PaymentRecord::recordRefund($rowTenantId, $id, $appliedCents, $nextStatus);

        Events::emit('payments.refunded', [
            'payment_id'     => $id,
            'tenant_id'      => $rowTenantId,
            'driver'         => $driver,
            'refund_ref'     => $res['refund_ref'] ?? null,
            'refunded_cents' => $appliedCents,
        ]);

        $this->success([
            'payment'        => PaymentRecord::find($id),
            'refund_ref'     => $res['refund_ref'] ?? null,
            'refunded_cents' => $appliedCents,
        ], 'Refund processed');
    }

    public function webhookStripe(): void
    {
        $this->handleWebhook('stripe');
    }

    public function webhookNetopia(): void
    {
        $this->handleWebhook('netopia');
    }

    private function handleWebhook(string $driver): void
    {
        $rawBody = (string) file_get_contents('php://input');
        $headers = $this->collectRequestHeaders();

        try {
            $gateway = GatewayResolver::driver($driver);
            $parsed  = $gateway->parseWebhook($rawBody, $headers);
        } catch (\Throwable $e) {
            error_log('Payments webhook (' . $driver . ') verification error: ' . $e->getMessage());
            $this->error('Invalid webhook signature or payload', 400);
            return;
        }

        if ($parsed === null || empty($parsed['provider_ref'])) {
            $this->error('Unrecognized webhook payload', 400);
            return;
        }

        $providerRef = (string) $parsed['provider_ref'];
        $status      = strtolower(trim((string) ($parsed['status'] ?? '')));

        // Netopia API v2 IPN: confirm settlement server-to-server via /operation/status (fail-closed)
        if ($driver === 'netopia' && $status === 'succeeded') {
            try {
                $verified = $gateway->retrievePayment($providerRef);
                if (strtolower((string) ($verified['status'] ?? '')) !== 'succeeded') {
                    $this->error('Netopia status verification did not confirm settlement', 422);
                    return;
                }
            } catch (\Throwable $e) {
                error_log('Payments webhook (netopia) status check error: ' . $e->getMessage());
                $this->error('Unable to verify Netopia settlement', 422);
                return;
            }
        }

        $row = PaymentRecord::findByProviderRef($driver, $providerRef);
        if ($row === null) {
            $this->error('Payment not found', 404);
            return;
        }

        $validationError = WebhookProcessor::validateTransition($row, $parsed);
        if ($validationError !== null) {
            $this->error($validationError, 422);
            return;
        }

        $eventId   = WebhookProcessor::resolveEventId($driver, $parsed, $rawBody);
        $eventType = (string) ($parsed['event'] ?? ($driver . '.webhook'));
        $claimed   = PaymentRecord::claimWebhookEvent($driver, $eventId, $providerRef, $eventType, $status);
        if (!$claimed) {
            $this->success(['received' => true, 'duplicate' => true]);
            return;
        }

        $rowTenantId = (int) ($row['tenant_id'] ?? 0);
        $rowId       = (int) ($row['id'] ?? 0);
        PaymentRecord::updateStatus($rowTenantId, $rowId, $status, $providerRef);

        Events::emit('payments.webhook.processed', [
            'payment_id'   => $rowId,
            'tenant_id'    => $rowTenantId,
            'driver'       => $driver,
            'event'        => $eventType,
            'event_id'     => $eventId,
            'provider_ref' => $providerRef,
            'status'       => $status,
        ]);

        $this->success(['received' => true, 'payment_id' => $rowId, 'status' => $status]);
    }

    /** @return array<string, string> */
    private function collectRequestHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $val) {
            if (!is_string($val)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = $val;
            }
        }
        return $headers;
    }

    public function drivers(): void
    {
        $this->success(['drivers' => GatewayResolver::available()]);
    }
}
