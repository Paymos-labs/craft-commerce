# Release Notes for Paymos for Craft Commerce

## [Unreleased]

## [1.1.3] - 2027-01-01

- fix(plugins): enforce fail-closed auth, refund/lock guards, and invoice ownership across 23 plugins

## [1.1.2] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)

## 1.1.1 - 2026-12-09

### Security
- Standardized all webhook HTTP error responses (`400`/`401`/`403`/`409`/`413`/`500`) in `Gateway::processWebHook()` on Paymos's canonical RFC 9457 `ProblemDetails` format (`Content-Type: application/problem+json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and `{type, title, status, detail, code}` payload with `type` anchored at `https://paymos.io/docs/errors/codes#<code>`), replacing all legacy `error`-key envelopes.
- Used `Response::FORMAT_RAW` with an explicitly JSON-encoded `$content` string and `$data = null` for webhook error responses so Craft/Yii2's `JsonResponseFormatter` preserves `application/problem+json; charset=utf-8` verbatim on the wire.
- Eliminated runtime exception-message inspection in webhook dispatch and allowlisted `InvoiceReverseVerifier` failure reasons to static safe RFC 9457 `(code, detail)` pairs, guaranteeing zero exception-message leakage over HTTP.
- Added secret and control-character redaction (`sk_live_*`, `sk_test_*`, `whsec_*`, `HMAC-SHA256`, and configured gateway secrets) to server-side exception logs across `purchase()`, `completePurchase()`, `refund()`, and `processWebHook()`.

## 1.1.0 - 2026-12-08

### Security
- Prevented early order completion in `completePurchase()` for unpaid, pending, underpaid, or confirming invoices (never returns `STATUS_PROCESSING`, which marks Craft Commerce orders complete; redirects back to validated `payment_url` or returns a non-completing failure instead).
- Added live reverse verification (`GET /v1/invoices/{id}` via `Paymos\Plugin\InvoiceReverseVerifier`), gateway ownership isolation (`gatewayId`), `project_id` / `order.external_id` / `is_test` (Sandbox vs Production) pinning, and live-order `AmountGuard` verification against cart-mutation bypass in both `processWebHook()` and `completePurchase()`.
- Strictly pinned API origin to `https://api.paymos.io` (`CredentialSet` validation in rules and runtime) and checkout redirects to canonical `payment_url` on `https://checkout.paymos.io` (dropped retired `checkout_url` fallback and rejected control characters, userinfo, and non-443 ports).
- Added `getTransactionHashFromWebhook()` mutex locking, commit-aware `event_id` deduplication via `Paymos\Webhook\WebhookEventProcessor` + `CraftEventStore`, 1 MiB raw webhook body limit (`413`), and strict HTTP status codes (`401`/`400`/`403`/`409`/`413`/`500`).
- Removed customer email PII from outgoing `client_id` payloads; now sends an opaque sanitized order reference.

### Added
- Reconciled `withdrawal.*` refund webhooks (`data.type === "refund"`) via `StatusMapper::withdrawalAction()` and `VerifiedRefund::fromApi()` (`GET /v1/refunds/{id}` + `GET /v1/invoices/{invoice_id}`), finalizing `TYPE_REFUND` transactions cleanly so Craft Commerce marks orders refunded and deducts `refundableAmountForTransaction()`.
- Added prior open invoice cancellation via `Paymos\Plugin\InvoiceReplacement::close()` before issuing replacement invoices on checkout retry.
- Added `transactionSupportsRefund()` concurrent refund guard and deterministic full-refund `external_order_id` derived from the parent purchase transaction hash.
- Added comprehensive settings validation in `Gateway::defineRules()` (rejecting Payout `rk_*` keys, mismatched Sandbox/Production secrets, non-`prj_*` project IDs, invalid `whsec_*` secrets, unknown networks, and untrusted base URLs).
- Added end-to-end automated tests for `Gateway`, `Plugin`, `CraftEventStore`, `PaymosMapper`, `PaymosResponse`, and canonical `sdk-conformance` signing/webhook vectors across PHP 8.2, 8.3, and 8.4.

### Fixed
- Omitted `network` automatically on all fiat-denominated invoices and incompatible crypto asset/network pairs (validating all 5 Paymos crypto assets against the 13 canonical deposit networks).
- Preserved full decimal precision for 3-decimal fiat (`KWD`, `BHD`, `OMR`), 0-decimal fiat (`JPY`, `KRW`), and 6-decimal crypto assets (`USDT`, `USDC`, `USD1`, `DAI`, and gold-backed `XAUT`), and allowed free `$0` line items (`unit_amount = "0"`) while omitting `products[]` on multi-currency orders.
- Guarded `App::parseEnv()` against non-string (`bool`/`null`) returns under `declare(strict_types=1)`.
- Returned HTTP `409` on unmatched webhooks for retry safety and HTTP `500` when transaction persistence fails, with structured `Craft::error` / `Craft::warning` logging.
- Wrapped `purchase()`, `completePurchase()`, and `refund()` in `try/catch (\Throwable)` with safe buyer-facing error responses to protect Craft mutex cleanup.
- Set `supportsPartialPayment()` and `cpPaymentsEnabled()` to `false`, removed redundant `updateOrderPaidInformation()`, removed duplicate Webhook URL and custom API Base URL fields from `gatewaySettings.twig`, and corrected Project ID setup instructions.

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
