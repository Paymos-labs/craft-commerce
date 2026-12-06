# Paymos for Craft Commerce

Official [Paymos](https://paymos.io) B2B stablecoin payment gateway for **Craft CMS 5.x** and **Craft Commerce 5.x**.

Accept **USDT, USDC, USD1, DAI**, and gold-backed **XAUT** across **13 mainnet networks** (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `SUI`, `PLASMA`) with **1.0% per settled invoice** (0.3% Enterprise on request) and **0% Paymos withdrawal commission**.

## Requirements

- Craft CMS `^5.0.0`
- Craft Commerce `^5.0.0`
- PHP `^8.2`
- A [Paymos](https://paymos.io) merchant account and project (`pk_test_*` for Sandbox, `pk_live_*` for Production)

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
   - **API Key**: `$PAYMOS_API_KEY` (`pk_test_*` for Sandbox or `pk_live_*` for Production)
   - **API Secret**: `$PAYMOS_API_SECRET` (`sk_test_*` or `sk_live_*`)
   - **Project ID**: `$PAYMOS_PROJECT_ID`
   - **Webhook Secret**: `$PAYMOS_WEBHOOK_SECRET` (`whsec_*`)
   - **Default Network** *(optional)*: Leave blank so customers choose any enabled network on the Paymos hosted checkout page, or lock to a specific network code.
4. Copy the read-only **Webhook URL** shown in the gateway settings and register it in the [Paymos Dashboard](https://app.paymos.io) under **Developers → Webhooks**.

## Security & Accounting Guarantees

- **Zero floating-point math**: Amounts are formatted as canonical decimal strings and validated through `Paymos\Plugin\AmountGuard` before completing an order.
- **Canonical webhook signing**: Every webhook is verified via `Paymos\Webhook\WebhookVerifier` against the `X-Webhook-Signature` (`t=<unix>,v1=<hex>[,v1=<hex>]`) header with constant-time comparison, 300-second replay window, and secret-rotation support.
- **Reverse verification**: Return callbacks (`completePurchase`) re-fetch the invoice directly from the Paymos Merchant API instead of trusting query parameters.
- **Refunds**: Full refunds can be initiated directly from Craft Commerce transactions via `POST /v1/refunds`.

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
