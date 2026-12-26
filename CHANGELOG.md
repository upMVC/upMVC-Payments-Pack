# Changelog

All notable changes to `bitshost/upmvc-payments-pack`.

## [Unreleased]

## [0.2.4] — Netopia Payments API v2 gateway (2026-12-13)

### Added
- **`NetopiaGateway`** (`netopia` driver) — API v2 key-based hosted checkout (`NETOPIA_API_KEY` + `NETOPIA_POS_SIGNATURE`, no private key required), sandbox/live toggle, and IPN parsing (supports constructor config for per-tenant SaaS credentials or `.env`).
- Registered `netopia` in `GatewayResolver`.

## [0.2.3] — Routes class contract fix (2026-12-12)

### Fixed
- Wrapped `src/Payments/Modules/Payments/Routes/Routes.php` in `class Routes` with `routes(Router $router): void` (matching upMVC auto-discovery contract) and fixed `addParamRoute()` HTTP methods argument.
- Added `composer audit --no-dev` to CI.

## [0.2.2] — RBAC on payment status + safer API (2026-11-28)

### Security
- **`PATCH /api/payments/{id}/status`** — `platform_admin` only; refused for online drivers (`stripe` / `paypal`); use webhooks instead.
- **`POST /api/payments`** — role gate (`tenant_owner` / `platform_admin`); no `$e->getMessage()` / `'raw'` leak (safe bank fields from `raw` / `raw.bank` only).
- **`PaymentRecord::find()`** — platform-admin lookup by id (no tenant scope).
- **`requireFields` / `success(..., 201)`** — aligned with kernel `BaseApiController` signature.

### Tests
- Source guard: updateStatus is platform_admin + offline-only; no exception/`raw` leak in create.

## [0.2.1] — PHPStan 2 + composer check (2026-11-26)

### Changed
- **QA** — PHPStan `^2.2`; Composer scripts `test` / `analyse` / `check`.
- Stripe/PayPal gateways call optional SDKs via helpers so analysis works without those packages installed.

## [0.2.0] — Drivers + saas-kit + PHP 8.3 (2026-11-02)

Requires **PHP 8.3+**, **upMVC ^2.4** (2.6+ on Packagist), **saas-pack ^1.1** (1.2+ recommended).

### Changed
- **PHP floor raised to `>=8.3`** — Composer + CI (`8.3` / `8.4`). Aligns with kernel and saas-pack.

### Compose
- **`saas-kit.json`** — optional-pack manifest for `saas-next` discovery (env keys, provider, agent hints)

### Drivers expansion

- **`CashGateway`** — cash / COD; pending until staff confirms
- **`BankTransferGateway`** — wire transfer; IBAN instructions from `PAYMENTS_BANK_*`
- **`StripeGateway`** — PaymentIntent create/retrieve + webhook parse when `stripe/stripe-php` is installed; clear error if missing
- **`PayPalGateway`** — stub with clear missing-SDK / not-wired errors; `suggest` paypal-server-sdk
- **`GatewayResolver`** — registers all built-ins; `available()` list
- **API** — optional `driver` on create; `GET /api/payments/drivers`; `PATCH /api/payments/{id}/status` for offline confirm

## [0.1.0] — Scaffold

Initial public skeleton (separate from `upmvc-saas-pack`).

#### Added
- **`PaymentsServiceProvider`**, **`PaymentGatewayInterface`**, **`ManualGateway`**, **`GatewayResolver`**
- **`PaymentRecord`** + migration **`001_payments_layer.sql`**
- Thin API `POST/GET /api/payments`
- Docs, CI, unit tests

#### Requires
- PHP >= 8.3 (current line; was >= 8.1 at 0.1.0 scaffold)
- `bitshost/upmvc` ^2.4
- `bitshost/upmvc-saas-pack` ^1.1
