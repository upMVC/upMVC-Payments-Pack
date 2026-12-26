<?php

declare(strict_types=1);

namespace BitsHost\UpmvcPayments\Gateway;

/**
 * Optional capability interface for gateways that support full or partial refunds.
 * Kept separate from PaymentGatewayInterface so existing custom drivers remain BC.
 */
interface RefundableGatewayInterface
{
    /**
     * Issue a full (amountCents = null) or partial refund for an existing payment.
     *
     * @return array{
     *   status:string,
     *   refund_ref:?string,
     *   refunded_cents:?int,
     *   raw?:array<string,mixed>
     * }
     */
    public function refundPayment(string $providerRef, ?int $amountCents = null, ?string $reason = null): array;
}
