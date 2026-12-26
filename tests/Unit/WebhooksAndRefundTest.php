<?php

declare(strict_types=1);

namespace BitsHost\UpmvcPayments\Tests\Unit;

use BitsHost\UpmvcPayments\Gateway\BankTransferGateway;
use BitsHost\UpmvcPayments\Gateway\CashGateway;
use BitsHost\UpmvcPayments\Gateway\ManualGateway;
use BitsHost\UpmvcPayments\Gateway\NetopiaGateway;
use BitsHost\UpmvcPayments\Gateway\RefundableGatewayInterface;
use BitsHost\UpmvcPayments\Gateway\StripeGateway;
use BitsHost\UpmvcPayments\WebhookProcessor;
use PHPUnit\Framework\TestCase;

final class WebhooksAndRefundTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('STRIPE_WEBHOOK_SECRET');
        unset($_ENV['STRIPE_WEBHOOK_SECRET']);
    }

    public function testStripeVerifySignatureAcceptsValidAndRejectsTamperedOrExpired(): void
    {
        $secret  = 'whsec_test_secret_123456';
        $payload = '{"id":"evt_1","type":"payment_intent.succeeded"}';
        $now     = 1700000000;
        $sig     = hash_hmac('sha256', $now . '.' . $payload, $secret);
        $header  = 't=' . $now . ',v1=' . $sig;

        self::assertTrue(StripeGateway::verifySignature($payload, $header, $secret, 300, $now + 10));
        self::assertFalse(StripeGateway::verifySignature($payload . ' ', $header, $secret, 300, $now + 10));
        self::assertFalse(StripeGateway::verifySignature($payload, $header, 'wrong_secret', 300, $now + 10));
        self::assertFalse(StripeGateway::verifySignature($payload, $header, $secret, 300, $now + 600));
    }

    public function testStripeParseWebhookExtractsAmountCurrencyAndEventId(): void
    {
        $secret  = 'whsec_unit_test_secret';
        putenv('STRIPE_WEBHOOK_SECRET=' . $secret);
        $_ENV['STRIPE_WEBHOOK_SECRET'] = $secret;

        $payload = (string) json_encode([
            'id'   => 'evt_unit_99',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id'              => 'pi_unit_99',
                    'status'          => 'succeeded',
                    'amount_received' => 4900,
                    'currency'        => 'eur',
                ],
            ],
        ]);
        $ts  = time();
        $sig = 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $payload, $secret);

        $gw  = new StripeGateway();
        $out = $gw->parseWebhook($payload, ['Stripe-Signature' => $sig]);

        self::assertSame('payment_intent.succeeded', $out['event']);
        self::assertSame('evt_unit_99', $out['event_id']);
        self::assertSame('pi_unit_99', $out['provider_ref']);
        self::assertSame('succeeded', $out['status']);
        self::assertSame(4900, $out['amount_cents']);
        self::assertSame('EUR', $out['currency']);
    }

    public function testNetopiaParseWebhookExtractsAmountOrNullWhenMissing(): void
    {
        $gw = new NetopiaGateway();

        $withAmount = (string) json_encode([
            'payment' => ['ntpID' => 'NTP-100', 'status' => 3, 'amount' => 125.50, 'currency' => 'RON'],
            'order'   => ['orderID' => 'ORD-100'],
        ]);
        $parsed = $gw->parseWebhook($withAmount, []);
        self::assertNotNull($parsed);
        self::assertSame(12550, $parsed['amount_cents']);
        self::assertSame('RON', $parsed['currency']);
        self::assertSame('netopia:NTP-100:3', $parsed['event_id']);

        $withoutAmount = (string) json_encode([
            'payment' => ['ntpID' => 'NTP-101', 'status' => 3],
            'order'   => ['orderID' => 'ORD-101'],
        ]);
        $parsedMissing = $gw->parseWebhook($withoutAmount, []);
        self::assertNotNull($parsedMissing);
        self::assertNull($parsedMissing['amount_cents']);
    }

    public function testWebhookProcessorFailsClosedOnMissingOrMismatchedAmountAndCurrency(): void
    {
        $row = [
            'id'           => 10,
            'tenant_id'    => 1,
            'amount_cents' => 5000,
            'currency'     => 'EUR',
            'status'       => 'pending',
        ];

        // Valid settlement
        self::assertNull(WebhookProcessor::validateTransition($row, [
            'status'       => 'succeeded',
            'amount_cents' => 5000,
            'currency'     => 'EUR',
        ]));

        // Missing amount => fail-closed
        self::assertNotNull(WebhookProcessor::validateTransition($row, [
            'status'       => 'succeeded',
            'amount_cents' => null,
            'currency'     => 'EUR',
        ]));

        // Underpaid amount => fail-closed
        self::assertNotNull(WebhookProcessor::validateTransition($row, [
            'status'       => 'succeeded',
            'amount_cents' => 100,
            'currency'     => 'EUR',
        ]));

        // Wrong currency => fail-closed
        self::assertNotNull(WebhookProcessor::validateTransition($row, [
            'status'       => 'succeeded',
            'amount_cents' => 5000,
            'currency'     => 'USD',
        ]));

        // Cannot regress refunded payment
        $refundedRow = array_merge($row, ['status' => 'refunded']);
        self::assertNotNull(WebhookProcessor::validateTransition($refundedRow, [
            'status'       => 'succeeded',
            'amount_cents' => 5000,
            'currency'     => 'EUR',
        ]));
    }

    public function testWebhookProcessorResolveEventIdFallback(): void
    {
        self::assertSame('evt_123', WebhookProcessor::resolveEventId('stripe', ['event_id' => 'evt_123'], '{}'));
        $fallback = WebhookProcessor::resolveEventId('netopia', [], '{"a":1}');
        self::assertStringStartsWith('netopia:', $fallback);
        self::assertSame(strlen('netopia:') + 64, strlen($fallback));
    }

    public function testOfflineGatewaysImplementRefundableInterface(): void
    {
        foreach ([new ManualGateway(), new CashGateway(), new BankTransferGateway()] as $gw) {
            self::assertInstanceOf(RefundableGatewayInterface::class, $gw);
            $res = $gw->refundPayment('ref_1', 1200, 'customer request');
            self::assertSame('refunded', $res['status']);
            self::assertNotEmpty($res['refund_ref']);
            self::assertSame(1200, $res['refunded_cents']);
        }
    }

    public function testMigration002DefinesIdempotencyAndWebhookEvents(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/002_payments_idempotency_webhooks.sql');
        self::assertStringContainsString('idempotency_key', $sql);
        self::assertStringContainsString('refunded_cents', $sql);
        self::assertStringContainsString('payment_webhook_events', $sql);
        self::assertStringContainsString('uq_pwe_driver_event', $sql);
    }
}
