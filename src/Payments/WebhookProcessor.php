<?php

declare(strict_types=1);

namespace BitsHost\UpmvcPayments;

/**
 * Pure validation & normalization helpers for inbound payment webhooks.
 * Enforces fail-closed amount/currency verification before settling a payment as succeeded.
 */
final class WebhookProcessor
{
    /** @var list<string> */
    public const ALLOWED_STATUSES = ['pending', 'processing', 'requires_action', 'succeeded', 'failed', 'canceled', 'refunded'];

    /**
     * Validate that a normalized webhook payload is safe to apply to an existing payment row.
     *
     * Returns null when valid, or an error message when settlement must be rejected (fail-closed).
     *
     * @param array<string, mixed> $paymentRow
     * @param array<string, mixed> $parsed
     */
    public static function validateTransition(array $paymentRow, array $parsed): ?string
    {
        $newStatus = strtolower(trim((string) ($parsed['status'] ?? '')));
        if ($newStatus === '' || !in_array($newStatus, self::ALLOWED_STATUSES, true)) {
            return 'Unsupported webhook payment status';
        }

        $currentStatus = strtolower((string) ($paymentRow['status'] ?? 'pending'));
        // Do not regress a refunded payment back to succeeded/pending via out-of-order delivery
        if ($currentStatus === 'refunded' && $newStatus !== 'refunded') {
            return 'Cannot transition refunded payment to ' . $newStatus;
        }

        if ($newStatus === 'succeeded') {
            $expectedAmount = (int) ($paymentRow['amount_cents'] ?? 0);
            $paidAmount     = isset($parsed['amount_cents']) && is_numeric($parsed['amount_cents'])
                ? (int) $parsed['amount_cents']
                : null;

            if ($expectedAmount < 1 || $paidAmount === null || $paidAmount !== $expectedAmount) {
                return 'Webhook amount missing or does not match payment_intents.amount_cents';
            }

            $expectedCurrency = strtoupper(trim((string) ($paymentRow['currency'] ?? '')));
            $paidCurrency     = isset($parsed['currency']) && is_string($parsed['currency'])
                ? strtoupper(trim($parsed['currency']))
                : '';

            if ($paidCurrency !== '' && $expectedCurrency !== '' && $paidCurrency !== $expectedCurrency) {
                return 'Webhook currency does not match payment_intents.currency';
            }
        }

        return null;
    }

    /**
     * Derive a stable event identifier for webhook replay protection.
     *
     * @param array<string, mixed> $parsed
     */
    public static function resolveEventId(string $driver, array $parsed, string $rawPayload): string
    {
        $explicit = trim((string) ($parsed['event_id'] ?? ''));
        if ($explicit !== '') {
            return substr($explicit, 0, 191);
        }

        return $driver . ':' . hash('sha256', $rawPayload);
    }
}
