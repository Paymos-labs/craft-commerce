<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\services;

use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\CredentialSet;
use Paymos\Plugin\InvoicePresentation;
use Paymos\Plugin\StatusMapper;

/**
 * Pure domain mapping and validation helpers between Craft Commerce
 * transactions/orders and the Paymos Merchant API v1 contract.
 */
final class PaymosMapper
{
    /**
     * Canonical Paymos mainnet deposit networks (13 total; NEAR and SUI are deposit-only).
     *
     * @var array<string, string>
     */
    public const SUPPORTED_NETWORKS = [
        '' => 'Customer selects on checkout (all enabled networks)',
        'TRC20' => 'Tron (TRC20)',
        'ERC20' => 'Ethereum (ERC20)',
        'BEP20' => 'BNB Smart Chain (BEP20)',
        'POLYGON' => 'Polygon (POLYGON)',
        'ARBITRUM' => 'Arbitrum One (ARBITRUM)',
        'OPTIMISM' => 'OP Mainnet (OPTIMISM)',
        'BASE' => 'Base (BASE)',
        'TON' => 'The Open Network (TON)',
        'AVAX' => 'Avalanche C-Chain (AVAX)',
        'SOL' => 'Solana (SOL)',
        'NEAR' => 'NEAR Protocol (NEAR, deposits only)',
        'SUI' => 'Sui (SUI, USDC deposits only)',
        'PLASMA' => 'Plasma (PLASMA, USDT)',
    ];

    /**
     * Canonical deposit networks supported by each Paymos crypto settlement asset
     * (4 stablecoins: USDT, USDC, USD1, DAI + 1 gold-backed asset: XAUT).
     *
     * @var array<string, list<string>>
     */
    public const CRYPTO_ASSET_NETWORKS = [
        'USDT' => ['TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'TON', 'AVAX', 'SOL', 'NEAR', 'PLASMA'],
        'USDC' => ['ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'BASE', 'AVAX', 'SOL', 'NEAR', 'SUI'],
        'USD1' => ['ERC20', 'SOL'],
        'DAI' => ['ERC20'],
        'XAUT' => ['ERC20'],
    ];

    /**
     * ISO 4217 three-decimal fiat currencies (fallback when Craft currency subunit metadata is unavailable).
     *
     * @var array<string, int>
     */
    private const FIAT_DECIMAL_OVERRIDES = [
        'BHD' => 3,
        'IQD' => 3,
        'JOD' => 3,
        'KWD' => 3,
        'LYD' => 3,
        'OMR' => 3,
        'TND' => 3,
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'ISK' => 0,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'PYG' => 0,
        'RWF' => 0,
        'UGX' => 0,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,
    ];

    private const MAX_DECIMAL_REGEX = '/\A(?:0|[1-9][0-9]{0,19})(?:\.[0-9]{1,18})?\z/';

    /**
     * Whether a currency code is one of the 5 Paymos crypto settlement assets.
     */
    public static function isCryptoCurrency(string $currency): bool
    {
        return array_key_exists(strtoupper(trim($currency)), self::CRYPTO_ASSET_NETWORKS);
    }

    /**
     * Whether a network code is one of the 13 canonical Paymos deposit networks.
     */
    public static function isSupportedDepositNetwork(string $network): bool
    {
        $code = strtoupper(trim($network));

        return $code !== '' && array_key_exists($code, self::SUPPORTED_NETWORKS);
    }

    /**
     * Whether the given deposit network is valid for the given Paymos crypto asset.
     * Always returns false for fiat currencies because Paymos fiat invoices must omit `network`.
     */
    public static function isNetworkCompatibleWithCurrency(string $currency, string $network): bool
    {
        $asset = strtoupper(trim($currency));
        $net = strtoupper(trim($network));

        if (!isset(self::CRYPTO_ASSET_NETWORKS[$asset]) || $net === '') {
            return false;
        }

        return in_array($net, self::CRYPTO_ASSET_NETWORKS[$asset], true);
    }

    /**
     * Resolve decimal precision for formatting a numeric amount in a given currency.
     *
     * Crypto assets (USDT, USDC, USD1, DAI, and gold-backed XAUT) preserve up to 6 fractional digits so
     * sub-cent values such as `0.004 XAUT` are never truncated to `0.00`.
     * Fiat currencies use Craft Commerce's ISO 4217 subunit count when available,
     * falling back to standard ISO 4217 overrides (e.g. KWD/BHD/OMR = 3, JPY/KRW = 0).
     */
    public static function currencyDecimals(string $currency, ?int $craftSubunit = null): int
    {
        $code = strtoupper(trim($currency));

        if (isset(self::CRYPTO_ASSET_NETWORKS[$code])) {
            return 6;
        }

        if ($craftSubunit !== null && $craftSubunit >= 0 && $craftSubunit <= 18) {
            return $craftSubunit;
        }

        return self::FIAT_DECIMAL_OVERRIDES[$code] ?? 2;
    }

    /**
     * Format a positive order/invoice amount as a canonical Paymos decimal string
     * without float rounding drift or scientific notation.
     */
    public static function formatDecimalAmount(string|int|float $amount, int $decimals = 2): string
    {
        $normalized = self::formatNonNegativeDecimalAmount($amount, $decimals);
        if ($normalized === '0') {
            throw new \InvalidArgumentException('Order amount must be a positive decimal.');
        }

        return $normalized;
    }

    /**
     * Format a non-negative amount (allowing "0" for free $0 line items) as a canonical
     * Paymos decimal string matching ^(?:0|[1-9][0-9]{0,19})(?:\.[0-9]{1,18})?$.
     */
    public static function formatNonNegativeDecimalAmount(string|int|float $amount, int $decimals = 2): string
    {
        $precision = max(0, min(18, $decimals));

        if (is_int($amount)) {
            if ($amount < 0) {
                throw new \InvalidArgumentException('Amount must be a non-negative decimal.');
            }
            $normalized = (string) $amount;
        } elseif (is_string($amount)) {
            $trimmed = trim($amount);
            $normalized = AmountGuard::normalizeDecimal($trimmed);
            if ($normalized === null || $normalized[0] === '-') {
                throw new \InvalidArgumentException('Amount must be a non-negative decimal.');
            }
        } else {
            if (!is_finite($amount) || $amount < 0.0) {
                throw new \InvalidArgumentException('Amount must be a finite non-negative decimal.');
            }
            $formatted = sprintf('%.' . $precision . 'F', $amount);
            $normalized = AmountGuard::normalizeDecimal($formatted);
            if ($normalized === null || $normalized[0] === '-') {
                throw new \InvalidArgumentException('Amount must be a non-negative decimal.');
            }
        }

        if (preg_match(self::MAX_DECIMAL_REGEX, $normalized) !== 1) {
            throw new \InvalidArgumentException('Amount exceeds Paymos decimal format limits.');
        }

        return $normalized;
    }

    /**
     * Build the POST /v1/invoices payload from order & transaction attributes.
     *
     * Rules enforced:
     *  - `network` is ALWAYS omitted for fiat currencies (Paymos rejects `network` on fiat invoices).
     *  - For crypto currencies (USDT, USDC, USD1, DAI, XAUT), `network` is included only when
     *    compatible with the asset's canonical Paymos deposit networks; incompatible pairs omit
     *    `network` cleanly so checkout offers valid networks. Unknown network codes are rejected.
     *  - `products[]` uses all-or-nothing normalization via `InvoicePresentation`.
     *
     * @param array<int, array{title: string, description?: ?string, quantity: int, unitAmount: string}> $lineItems
     * @return array<string, mixed>
     */
    public static function buildInvoicePayload(
        string $projectId,
        string|int|float $amount,
        string $currency,
        string $externalOrderId,
        ?string $defaultNetwork = null,
        ?string $clientId = null,
        array $lineItems = [],
        ?int $currencyDecimals = null
    ): array {
        $projectId = trim($projectId);
        if ($projectId === '') {
            throw new \InvalidArgumentException('Paymos projectId is required.');
        }

        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            throw new \InvalidArgumentException('Order currency is required.');
        }

        $externalOrderId = trim($externalOrderId);
        if ($externalOrderId === '') {
            throw new \InvalidArgumentException('externalOrderId is required.');
        }

        $decimals = $currencyDecimals ?? self::currencyDecimals($currency);

        $payload = [
            'project_id' => $projectId,
            'amount' => self::formatDecimalAmount($amount, $decimals),
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        $network = strtoupper(trim((string) $defaultNetwork));
        if ($network !== '') {
            if (!self::isSupportedDepositNetwork($network)) {
                throw new \InvalidArgumentException("Unsupported Paymos network code: {$network}");
            }
            if (self::isNetworkCompatibleWithCurrency($currency, $network)) {
                $payload['network'] = $network;
            }
        }

        $sanitizedClientId = self::sanitizeClientId($clientId);
        if ($sanitizedClientId !== null) {
            $payload['client_id'] = $sanitizedClientId;
        }

        if ($lineItems !== []) {
            $normalizedProducts = [];
            $allValid = true;
            foreach ($lineItems as $item) {
                $normalized = InvoicePresentation::normalizeProduct(
                    $item['title'] ?? null,
                    $item['description'] ?? null,
                    $item['quantity'] ?? null,
                    $item['unitAmount'] ?? null
                );
                if ($normalized === null) {
                    $allValid = false;
                    break;
                }
                $normalizedProducts[] = $normalized;
            }
            if ($allValid && count($normalizedProducts) > 0 && count($normalizedProducts) <= InvoicePresentation::MAX_ITEMS) {
                $payload['products'] = $normalizedProducts;
            }
        }

        return $payload;
    }

    /**
     * Sanitize an opaque non-PII client identifier (<= 200 UTF-16 code units, no NUL/control chars/markup).
     */
    public static function sanitizeClientId(?string $clientId): ?string
    {
        if ($clientId === null) {
            return null;
        }

        $clean = str_replace("\0", '', strip_tags($clientId));
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $clean);
        if (!is_string($clean)) {
            return null;
        }

        $clean = trim($clean);
        if ($clean === '' || preg_match('//u', $clean) !== 1) {
            return null;
        }

        return self::truncateUtf16($clean, 200);
    }

    /**
     * Map a Paymos invoice webhook event or live invoice status strictly via
     * `StatusMapper::invoiceAction()` (never legacy `paymentAction()`):
     *   - 'success' => terminal paid (`paid` / `paid_over`)
     *   - 'pending' => open / in-flight (`awaiting_client`, `awaiting_payment`, `confirming`, `underpaid_waiting`)
     *   - 'failed'  => terminal unpaid (`underpaid`, `expired`, `cancelled`)
     *   - 'ignore'  => non-mutating advisory (`invoice.paid_late`) or unknown
     */
    public static function mapInvoiceOutcome(?string $eventType, ?string $status): string
    {
        $evt = strtolower(trim((string) $eventType));
        $st = strtolower(trim((string) $status));

        if ($evt === '' && $st === 'awaiting_client') {
            return 'pending';
        }

        $action = StatusMapper::invoiceAction($evt, $st);

        return match ($action) {
            StatusMapper::ACTION_PAYMENT_COMPLETE => 'success',
            StatusMapper::ACTION_AWAITING_PAYMENT, StatusMapper::ACTION_CONFIRMING => 'pending',
            StatusMapper::ACTION_FAIL_ORDER, StatusMapper::ACTION_CANCEL_ORDER => 'failed',
            default => 'ignore',
        };
    }

    /**
     * Validate a live invoice fetched from GET /v1/invoices/{id} against expected
     * invoice ID, project ID, transaction hash (`order.external_id`), and environment (`is_test`).
     *
     * Returns null when valid, or a stable machine-readable reason code when invalid.
     *
     * @param array<string, mixed> $invoice
     */
    public static function verifyFetchedInvoice(
        array $invoice,
        string $expectedInvoiceId,
        string $expectedProjectId,
        string $expectedExternalOrderId,
        bool $expectedIsSandbox
    ): ?string {
        foreach (['invoice_id', 'project_id', 'status'] as $key) {
            if (!isset($invoice[$key]) || !is_string($invoice[$key]) || trim($invoice[$key]) === '') {
                return 'api_missing_or_invalid_' . $key;
            }
        }

        if ($invoice['invoice_id'] !== $expectedInvoiceId) {
            return 'invoice_mismatch';
        }
        if ($invoice['project_id'] !== $expectedProjectId) {
            return 'project_mismatch';
        }
        if (!isset($invoice['is_test']) || !is_bool($invoice['is_test']) || $invoice['is_test'] !== $expectedIsSandbox) {
            return 'environment_mismatch';
        }

        if (!isset($invoice['order']) || !is_array($invoice['order'])) {
            return 'api_missing_or_invalid_order';
        }
        foreach (['external_id', 'amount', 'currency'] as $key) {
            if (!isset($invoice['order'][$key]) || !is_string($invoice['order'][$key]) || trim($invoice['order'][$key]) === '') {
                return 'api_missing_or_invalid_order_' . $key;
            }
        }
        if ($invoice['order']['external_id'] !== $expectedExternalOrderId) {
            return 'external_order_mismatch';
        }

        $normalized = AmountGuard::normalizeDecimal($invoice['order']['amount']);
        if ($normalized === null || $normalized === '0' || $normalized[0] === '-') {
            return 'api_invalid_order_amount';
        }

        return null;
    }

    /**
     * Verify that the settled Paymos invoice matches both the Craft Commerce transaction
     * and the live Craft order amount/currency (and optional webhook event order snapshot).
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed>|null $eventData
     */
    public static function isInvoiceSafeForTransaction(
        array $invoice,
        string $expectedAmount,
        string $expectedCurrency,
        ?string $liveOrderAmount = null,
        ?string $liveOrderCurrency = null,
        ?array $eventData = null
    ): bool {
        $order = isset($invoice['order']) && is_array($invoice['order']) ? $invoice['order'] : [];
        $invoiceAmount = is_string($order['amount'] ?? null)
            ? $order['amount']
            : (is_string($invoice['amount'] ?? null) ? $invoice['amount'] : '');
        $invoiceCurrency = is_string($order['currency'] ?? null)
            ? $order['currency']
            : (is_string($invoice['currency'] ?? null) ? $invoice['currency'] : '');

        $eventOrder = is_array($eventData['order'] ?? null) ? $eventData['order'] : [];
        $eventAmount = is_string($eventOrder['amount'] ?? null) ? $eventOrder['amount'] : $invoiceAmount;
        $eventCurrency = is_string($eventOrder['currency'] ?? null) ? $eventOrder['currency'] : $invoiceCurrency;

        if (!AmountGuard::isSafeToComplete(
            $invoiceAmount,
            $invoiceCurrency,
            $expectedAmount,
            $expectedCurrency,
            $eventAmount,
            $eventCurrency
        )) {
            return false;
        }

        if ($liveOrderAmount !== null || $liveOrderCurrency !== null) {
            return AmountGuard::isSafeToComplete(
                $invoiceAmount,
                $invoiceCurrency,
                (string) $liveOrderAmount,
                (string) $liveOrderCurrency,
                $eventAmount,
                $eventCurrency
            );
        }

        return true;
    }

    /**
     * Validate that an API base URL matches the pinned canonical Paymos Merchant API origin
     * (`https://api.paymos.io`, optional port 443, no userinfo/path/query/fragment),
     * matching `Paymos\Plugin\CredentialSet::isAllowedBaseUrl()`.
     */
    public static function isAllowedApiBaseUrl(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return true;
        }

        $trimmed = trim($value);
        if (
            strlen($trimmed) > 2048
            || preg_match('/[\x00-\x20\x7f]/', $trimmed) === 1
            || filter_var($trimmed, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        return $scheme === 'https'
            && $host === 'api.paymos.io'
            && ($port === null || $port === 443);
    }

    /**
     * Strictly extract and validate the canonical `payment_url` from a Paymos invoice response.
     *
     * Rejects retired `checkout_url`, control characters/whitespace, userinfo, non-HTTPS schemes,
     * non-443 ports, and any host other than `checkout.paymos.io`.
     *
     * @param array<string, mixed> $invoice
     */
    public static function extractCheckoutUrl(array $invoice): ?string
    {
        $url = $invoice['payment_url'] ?? null;
        if (!is_string($url) || $url === '' || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (
            $scheme !== 'https'
            || $host !== 'checkout.paymos.io'
            || isset($parts['user'])
            || isset($parts['pass'])
            || ($port !== null && $port !== 443)
        ) {
            return null;
        }

        return $url;
    }

    /**
     * Construct a deterministic `external_order_id` for full refund initiation from the
     * parent settled purchase transaction's hash (<= 200 UTF-16 code units).
     *
     * Attempt 0 (`craft_refund_{parentHash}`) ensures network-timeout retries reuse the exact
     * same idempotency key; confirmed retries after a failed/cancelled withdrawal increment
     * `$retryAttempt` (`craft_refund_{parentHash}_r1`, `_r2`, ...) so Paymos creates a fresh
     * withdrawal instead of replaying the failed/cancelled one.
     */
    public static function buildRefundExternalOrderId(string $parentTransactionHash, int $retryAttempt = 0): string
    {
        if ($retryAttempt < 0) {
            throw new \InvalidArgumentException('Refund retry attempt must be non-negative.');
        }

        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', trim($parentTransactionHash)) ?: 'tx';
        $prefix = 'craft_refund_';
        if ($retryAttempt === 0) {
            return substr($prefix . $clean, 0, 200);
        }

        $suffix = '_r' . $retryAttempt;
        $maxHashLength = 200 - strlen($prefix) - strlen($suffix);

        return $prefix . substr($clean, 0, max(1, $maxHashLength)) . $suffix;
    }

    /**
     * Extract the parent transaction hash from a deterministic refund `external_order_id`,
     * stripping an optional `_r[1-9][0-9]*` retry suffix.
     */
    public static function parseParentHashFromRefundExternalOrderId(string $externalOrderId): ?string
    {
        if (preg_match('/\Acraft_refund_([A-Za-z0-9_-]{1,187})\z/', trim($externalOrderId), $matches) !== 1) {
            return null;
        }

        $hash = preg_replace('/_r[1-9][0-9]*\z/', '', $matches[1]);

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * Return the canonical default API base URL (`https://api.paymos.io`).
     */
    public static function defaultApiBaseUrl(): string
    {
        return CredentialSet::DEFAULT_BASE_URL;
    }

    private static function truncateUtf16(string $value, int $maxUnits): string
    {
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return '';
        }

        $units = 0;
        $out = '';
        foreach ($chars as $ch) {
            // In UTF-8, 4-byte sequences are astral code points (2 UTF-16 code units); 1-3 bytes are BMP (1 unit).
            $cost = strlen($ch) === 4 ? 2 : 1;
            if ($units + $cost > $maxUnits) {
                break;
            }
            $units += $cost;
            $out .= $ch;
        }

        return trim($out);
    }
}
