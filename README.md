# upMVC Payments Pack

Installable payments pack for upMVC SaaS apps (`bitshost/upmvc-payments-pack`).

**Separate from** [`upmvc-saas-pack`](https://github.com/upMVC/upMVC-SaaS-Pack) (tenancy + Harvest ops).

**Current release:** [**v0.3.0**](https://github.com/upMVC/upMVC-Payments-Pack/releases/tag/v0.3.0) — built-in Stripe & Netopia webhook routes (fail-closed amount/currency verification + replay protection), `Idempotency-Key` on create, `RefundableGatewayInterface` + `POST /api/payments/{id}/refund`, and upMVC `Events` (`payments.webhook.processed`, `payments.refunded`).

## Architecture

```text
bitshost/upmvc                 → kernel
bitshost/upmvc-saas-pack       → tenancy + Harvest
bitshost/upmvc-payments-pack   → this pack
host app                       → domain pricing / “what to charge”
```

## Drivers (v1)

| Driver | Composer | Behavior |
|--------|----------|----------|
| `manual` | — | Generic offline pending |
| `cash` | — | Cash / COD — pending until staff marks succeeded |
| `bank_transfer` | — | Wire transfer — pending + IBAN instructions from `.env` |
| `stripe` | `composer require stripe/stripe-php` | PaymentIntent + webhook parse when SDK present |
| `netopia` | Built-in (API v2; optional `netopia/payment2` for X.509 JWT IPN) | API Key + POS Signature hosted checkout & IPN (no `private.key` required) |
| `paypal` | `composer require paypal/paypal-server-sdk` | Stub until Order/Capture wired — clear error if SDK missing |

**Do not** hard-require Stripe/PayPal in this pack — apps that only need cash/bank stay lean.

## Install

```bash
composer require bitshost/upmvc-payments-pack
# optional:
composer require stripe/stripe-php
```

```php
// src/Etc/packages.php
return [
    \BitsHost\UpmvcSaas\SaasServiceProvider::class,
    \BitsHost\UpmvcPayments\PaymentsServiceProvider::class,
];
```

### `.env`

```env
PAYMENTS_DRIVER=manual
# PAYMENTS_DRIVER=cash
# PAYMENTS_DRIVER=bank_transfer
# PAYMENTS_DRIVER=stripe
# PAYMENTS_DRIVER=netopia

# bank_transfer
PAYMENTS_BANK_IBAN=
PAYMENTS_BANK_BIC=
PAYMENTS_BANK_BENEFICIARY=
PAYMENTS_BANK_NAME=

# stripe (only if driver=stripe)
STRIPE_SECRET_KEY=
STRIPE_WEBHOOK_SECRET=

# netopia (only if driver=netopia — API v2 key-based)
NETOPIA_POS_SIGNATURE=
NETOPIA_API_KEY=
NETOPIA_SANDBOX=true
NETOPIA_NOTIFY_URL=
NETOPIA_RETURN_URL=
```

Run host migrations (kernel → saas-pack → payments-pack → app).

## API

| Method | Path | Role |
|--------|------|------|
| GET | `/api/payments/drivers` | List built-in drivers |
| POST | `/api/payments` | Create intent (`amount_cents`, `currency`, optional `driver`, optional `Idempotency-Key` header) |
| GET | `/api/payments/{id}` | Show (tenant-scoped) |
| PATCH | `/api/payments/{id}/status` | Staff confirm offline (`status=succeeded` etc., `platform_admin` only) |
| POST | `/api/payments/{id}/refund` | Full or partial refund (`platform_admin` or `tenant_owner`, `RefundableGatewayInterface`) |
| POST | `/api/payments/webhooks/stripe` | Inbound Stripe webhook (rate-limited, HMAC verified, fail-closed amount check, replay-protected) |
| POST | `/api/payments/webhooks/netopia` | Inbound Netopia API v2 IPN (rate-limited, server-to-server `/operation/status` verified, fail-closed amount check) |

Host apps can listen to `Events::listen('payments.webhook.processed', ...)` and `Events::listen('payments.refunded', ...)` to react to settled payments without duplicating webhook routes.

## Library usage

```php
use BitsHost\UpmvcPayments\Gateway\GatewayResolver;
use BitsHost\UpmvcPayments\PaymentRecord;

$gateway = GatewayResolver::driver('bank_transfer'); // or null → PAYMENTS_DRIVER
$result  = $gateway->createPayment([/* … */]);
```

## Compose discovery

This pack ships **`saas-kit.json`** so host `saas-next` (from saas-pack) can see payments as an optional layer:

```bash
php vendor/bitshost/upmvc-saas-pack/bin/saas-next.php packs
php vendor/bitshost/upmvc-saas-pack/bin/saas-next.php doctor
```

## Docs

- [`docs/01-architecture.md`](docs/01-architecture.md)
- [`AGENTS.md`](AGENTS.md)
- [`CHANGELOG.md`](CHANGELOG.md)
