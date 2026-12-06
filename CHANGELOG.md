# Release Notes for Paymos for Craft Commerce

## 1.0.1 - 2026-12-06

### Fixed
- Aligned gateway invoice and refund ID extraction with canonical Paymos Merchant API v1 wire fields (`invoice_id`, `payment_url`, `withdrawal_id`).
- Updated CI workflow to check out `Paymos-labs/php-sdk` alongside the plugin test suite.

## 1.0.0 - 2026-12-06

### Added
- Initial release of the official [Paymos](https://paymos.io) payment gateway for Craft Commerce 5.x.
- Hosted invoice checkout redirect powered by `paymos/php-sdk` (`^1.13`), supporting USDT, USDC, USD1, DAI, and gold-backed XAUT across 13 networks (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `SUI`, `PLASMA`).
- Canonical `X-Webhook-Signature` (`t=<unix>,v1=<hex>[,v1=<hex>]`) HMAC-SHA256 verification with dual-secret rotation and `AmountGuard` invoice-vs-order protection.
- Full invoice refund initiation directly from the Craft Commerce control panel via `POST /v1/refunds`.
- Full Craft `.env` variable support (`$PAYMOS_API_KEY`, `$PAYMOS_API_SECRET`, `$PAYMOS_PROJECT_ID`, `$PAYMOS_WEBHOOK_SECRET`).
