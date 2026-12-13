<?php

declare(strict_types=1);

namespace BitsHost\UpmvcPayments\Tests;

use BitsHost\UpmvcPayments\Gateway\GatewayResolver;
use BitsHost\UpmvcPayments\Gateway\NetopiaGateway;
use PHPUnit\Framework\TestCase;

final class NetopiaGatewayTest extends TestCase
{
    protected function tearDown(): void
    {
        GatewayResolver::clear();
    }

    public function testRegisteredInGatewayResolver(): void
    {
        $driver = GatewayResolver::driver('netopia');
        self::assertInstanceOf(NetopiaGateway::class, $driver);
        self::assertSame('netopia', $driver->name());
        self::assertContains('netopia', GatewayResolver::available());
    }

    public function testSandboxVsLiveBaseUrl(): void
    {
        $sandbox = new NetopiaGateway(['sandbox' => true]);
        self::assertTrue($sandbox->isSandbox());
        self::assertSame(NetopiaGateway::SANDBOX_BASE, $sandbox->baseUrl());

        $live = new NetopiaGateway(['sandbox' => false]);
        self::assertFalse($live->isSandbox());
        self::assertSame(NetopiaGateway::LIVE_BASE, $live->baseUrl());
    }

    public function testMapNetopiaStatusCodes(): void
    {
        self::assertSame('succeeded', NetopiaGateway::mapNetopiaStatus(3));
        self::assertSame('processing', NetopiaGateway::mapNetopiaStatus(5));
        self::assertSame('failed', NetopiaGateway::mapNetopiaStatus(12));
        self::assertSame('requires_action', NetopiaGateway::mapNetopiaStatus(15));
        self::assertSame('pending', NetopiaGateway::mapNetopiaStatus(99));
    }

    public function testParseWebhookNormalizesIpnPayload(): void
    {
        $gw      = new NetopiaGateway();
        $payload = json_encode([
            'payment' => ['ntpID' => 'NTP-999', 'status' => 3],
            'order'   => ['orderID' => 'SM-2026-0001'],
        ]);

        $parsed = $gw->parseWebhook((string) $payload, []);
        self::assertNotNull($parsed);
        self::assertSame('netopia.ipn.succeeded', $parsed['event']);
        self::assertSame('NTP-999', $parsed['provider_ref']);
        self::assertSame('succeeded', $parsed['status']);
    }

    public function testCreatePaymentThrowsWhenCredentialsMissing(): void
    {
        $gw = new NetopiaGateway(['api_key' => '', 'pos_signature' => '']);
        $this->expectException(\RuntimeException::class);
        $gw->createPayment([
            'tenant_id'    => 1,
            'amount_cents' => 1500,
            'currency'     => 'RON',
        ]);
    }
}
