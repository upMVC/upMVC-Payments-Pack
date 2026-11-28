<?php

namespace App\Modules\Api\Modules\Payments;

use BitsHost\UpmvcPayments\Gateway\GatewayResolver;
use BitsHost\UpmvcPayments\PaymentRecord;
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
            'tenant_id'    => $tenantId,
            'amount_cents' => $amount,
            'currency'     => $currency,
            'driver'       => $gateway->name(),
            'status'       => (string) ($result['status'] ?? 'pending'),
            'provider_ref' => $result['provider_ref'] ?? null,
            'description'  => isset($body['description']) ? (string) $body['description'] : null,
            'metadata'     => is_array($body['metadata'] ?? null) ? $body['metadata'] : null,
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
     * platform_admin only. Online drivers (stripe/paypal) must use webhooks.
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

    public function drivers(): void
    {
        $this->success(['drivers' => GatewayResolver::available()]);
    }
}
