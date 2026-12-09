# Paymos for Craft Commerce

Official [Paymos](https://paymos.io) custodial payment gateway for **Craft CMS 5.x** and **Craft Commerce 5.x**.

Accept **4 stablecoins (USDT, USDC, USD1, DAI)** and **1 gold-backed asset (XAUT)** across **13 mainnet deposit networks** (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `SUI`, `PLASMA`; withdrawals are supported on **11 networks**, with `NEAR` and `SUI` deposit-only). Standard processing is **1.0% per settled incoming transfer** (Enterprise `0.3%` on request) with **no Paymos withdrawal commission** (subsidised route network fees apply).

## Requirements

- Craft CMS `^5.0.0`
- Craft Commerce `^5.0.0`
- PHP `^8.2`
- A [Paymos](https://paymos.io) merchant account and project (`pk_test_*` / `sk_test_*` for Sandbox, `pk_live_*` / `sk_live_*` for Production)

## Installation

Install from the Craft Plugin Store or via Composer:

```bash
composer require paymos/craft-commerce
php craft plugin/install paymos-commerce
```

## Configuration

1. Open **Commerce → Settings → Gateways → + New gateway** in the Craft Control Panel.
2. Choose **Paymos Stablecoin Checkout** as the gateway type.
3. Configure credentials (environment variables recommended via `.env`):
   - **API Key**: `$PAYMOS_API_KEY` — Payment key (`pk_test_*` for Sandbox or `pk_live_*` for Production; never use Payout `rk_*` keys).
   - **API Secret**: `$PAYMOS_API_SECRET` — matching Payment secret (`sk_test_*` or `sk_live_*`).
   - **Project ID**: `$PAYMOS_PROJECT_ID` — Paymos Project ID (`prj_*`) from **Projects** in the [Paymos Dashboard](https://app.paymos.io).
   - **Webhook Secret**: `$PAYMOS_WEBHOOK_SECRET` (`whsec_*`) from **Developers → Webhooks**.
   - **Default Network** *(optional, crypto orders only)*: Applies **only** to crypto-denominated orders (`USDT`, `USDC`, `USD1`, `DAI`, `XAUT`) when the selected network supports that asset. Automatically omitted for fiat currencies (such as `USD`, `EUR`, `KWD`, `JPY`) and incompatible asset/network pairs. Leave blank to let buyers pick any enabled network on Paymos hosted checkout.
4. Copy the **Webhook URL** automatically displayed by Craft Commerce on the gateway settings screen and register it in the Paymos Dashboard under **Developers → Webhooks**.
5. Configure your Project's **Success URL** and **Failure URL** in the Paymos Dashboard under **Projects**.

## Offsite Checkout & Return Flow

- When a buyer starts checkout, Craft Commerce creates a redirect transaction and redirects the buyer to the strictly validated Paymos hosted checkout page (`https://checkout.paymos.io`). If an older unpaid Paymos checkout session exists for the same order, the gateway closes it via `POST /v1/invoices/{id}/cancel` before issuing a replacement invoice.
- Paymos hosted checkout redirects buyers to the **Success URL** or **Failure URL** configured on the Project in the Paymos Dashboard.
- **Authoritative order settlement is webhook-driven**: Paymos sends signed `invoice.*` webhooks to the Craft Commerce gateway **Webhook URL**, and Craft Commerce marks the order paid once the webhook signature, `event_id` deduplication, live reverse verification (`GET /v1/invoices/{id}`), environment/project isolation, and live-order `AmountGuard` checks all pass.
- If your storefront return URL invokes Craft Commerce's `completePurchase` endpoint with `commerceTransactionHash`, the gateway re-fetches the invoice live from Paymos (`GET /v1/invoices/{id}`) and completes the order **only** when the invoice is reverse-verified as `paid` or `paid_over` for the live order amount and currency. Open or confirming invoices never complete the order early — buyers are redirected back to Paymos checkout or shown a pending message until settlement finishes.

## Security & Accounting Guarantees

- **Zero floating-point math for string/integer amounts & exact currency precision**: Amounts are formatted as canonical Paymos decimal strings respecting ISO 4217 fiat subunits (e.g. `KWD`/`BHD`/`OMR` 3 decimals, `JPY`/`KRW` 0 decimals) and 6-decimal precision for crypto assets (`USDT`, `USDC`, `USD1`, `DAI`, and gold-backed `XAUT`), and verified with `Paymos\Plugin\AmountGuard` against both the transaction snapshot and the live Craft Commerce order.
- **Canonical webhook signing, deduplication & RFC 9457 ProblemDetails errors**: Every webhook enforces a 1 MiB body limit, verifies `X-Webhook-Signature` (`t=<unix>,v1=<hex>[,v1=<hex>]`) via `Paymos\Webhook\WebhookVerifier` (constant-time comparison, 300-second replay window, secret rotation), serializes concurrent requests via Craft's transaction mutex (`getTransactionHashFromWebhook()`), and persists `event_id` deduplication via `Paymos\Webhook\WebhookEventProcessor` only after transaction persistence succeeds. All webhook HTTP error responses (`4xx`/`5xx`) return Paymos's canonical RFC 9457 `ProblemDetails` (`Content-Type: application/problem+json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`) with static safe messages and zero exception-message leakage.
- **Live reverse verification & isolation**: Both `processWebHook()` and `completePurchase()` verify gateway ownership (`gatewayId`), re-fetch live state from `https://api.paymos.io` (`InvoiceReverseVerifier` / `VerifiedRefund`), pin `project_id`, `order.external_id`, and `is_test` (Sandbox vs Production), and reject cart-mutation mismatches for manual review.
- **Pinned origins**: Outbound API requests are strictly pinned to `https://api.paymos.io` and buyer redirects are strictly pinned to `https://checkout.paymos.io`.
- **Full refunds & refund webhook reconciliation**: Full refunds can be initiated from settled Craft Commerce purchase transactions via `POST /v1/refunds` using a deterministic idempotency key derived from the parent transaction hash, and reconciled asynchronously through reverse-verified `withdrawal.*` (`type = "refund"`) webhooks.

## Documentation & Links

- Website: [paymos.io](https://paymos.io)
- API & Integration Docs: [paymos.io/docs/overview](https://paymos.io/docs/overview)
- Webhooks Specification: [paymos.io/docs/webhooks](https://paymos.io/docs/webhooks)
- Supported Currencies & Networks: [paymos.io/docs/supported-currencies](https://paymos.io/docs/supported-currencies)
- Pricing: [paymos.io/pricing](https://paymos.io/pricing)
- PHP SDK: [`paymos/php-sdk`](https://github.com/Paymos-labs/php-sdk)

## Testing

```bash
php tests/run.php
```

## License

MIT — see [LICENSE.md](LICENSE.md).
