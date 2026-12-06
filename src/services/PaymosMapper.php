<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\services;

use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\InvoicePresentation;
use Paymos\Plugin\StatusMapper;

/**
 * Pure domain mapping helpers between Craft Commerce transactions/orders
 * and the Paymos Merchant API v1 contract.
 */
final class PaymosMapper
{
    /**
     * Canonical Paymos mainnet deposit networks.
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
     * Format a numeric/string order amount as a canonical decimal string with
     * no grouping separators or floating-point rounding drift.
     */
    public static function formatDecimalAmount(string|int|float $amount, int $decimals = 2): string
    {
        if (is_string($amount)) {
            $normalized = AmountGuard::normalizeDecimal($amount);
            if ($normalized !== null && $normalized !== '0' && $normalized[0] !== '-') {
                return $normalized;
            }
        }

        $formatted = number_format((float) $amount, max(0, $decimals), '.', '');
        $normalized = AmountGuard::normalizeDecimal($formatted);
        if ($normalized === null || $normalized === '0' || $normalized[0] === '-') {
            throw new \InvalidArgumentException('Order amount must be a positive decimal.');
        }

        return $normalized;
    }

    /**
     * Build the POST /v1/invoices payload from order & transaction attributes.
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
        int $currencyDecimals = 2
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

        $payload = [
            'project_id' => $projectId,
            'amount' => self::formatDecimalAmount($amount, $currencyDecimals),
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        $network = strtoupper(trim((string) $defaultNetwork));
        if ($network !== '') {
            if (!array_key_exists($network, self::SUPPORTED_NETWORKS)) {
                throw new \InvalidArgumentException("Unsupported Paymos network code: {$network}");
            }
            $payload['network'] = $network;
        }

        if ($clientId !== null && trim($clientId) !== '') {
            $payload['client_id'] = trim($clientId);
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
     * Map a Paymos invoice status or webhook event to a Craft Commerce transaction outcome:
     *   - 'success'    => terminal paid (`paid` / `paid_over` + AmountGuard passed)
     *   - 'processing' => payment in flight (`awaiting_client`, `awaiting_payment`, `confirming`, `underpaid_waiting`)
     *   - 'failed'     => terminal failure/cancellation (`underpaid`, `expired`, `cancelled`)
     *   - 'ignore'     => non-mutating advisory / late payment note
     */
    public static function mapInvoiceOutcome(?string $eventType, ?string $status): string
    {
        $evt = strtolower(trim((string) $eventType));
        $st = strtolower(trim((string) $status));

        if ($evt === 'invoice.paid_late') {
            return 'ignore';
        }

        if ($evt === 'invoice.paid' || $evt === 'invoice.paid_over') {
            return 'success';
        }

        if ($evt === '' && ($st === 'paid' || $st === 'paid_over')) {
            return 'success';
        }

        $action = StatusMapper::paymentAction($evt, $st);

        return match ($action) {
            StatusMapper::ACTION_FAILED, StatusMapper::ACTION_CANCELLED => 'failed',
            StatusMapper::ACTION_PROCESSING => 'processing',
            default => $st === 'awaiting_client' ? 'processing' : 'ignore',
        };
    }

    /**
     * Verify that the settled Paymos invoice matches the Craft Commerce transaction
     * amount and currency before marking payment successful.
     *
     * @param array<string, mixed> $invoice
     */
    public static function isInvoiceSafeForTransaction(
        array $invoice,
        string $expectedAmount,
        string $expectedCurrency
    ): bool {
        $order = isset($invoice['order']) && is_array($invoice['order']) ? $invoice['order'] : [];
        $invoiceAmount = (string) ($invoice['amount'] ?? ($order['amount'] ?? ''));
        $invoiceCurrency = (string) ($invoice['currency'] ?? ($order['currency'] ?? ''));
        $eventAmount = (string) ($order['amount'] ?? $invoiceAmount);
        $eventCurrency = (string) ($order['currency'] ?? $invoiceCurrency);

        return AmountGuard::isSafeToComplete(
            $invoiceAmount,
            $invoiceCurrency,
            $expectedAmount,
            $expectedCurrency,
            $eventAmount,
            $eventCurrency
        );
    }

    /**
     * Extract checkout URL from a Paymos invoice payload.
     *
     * @param array<string, mixed> $invoice
     */
    public static function extractCheckoutUrl(array $invoice): ?string
    {
        $url = $invoice['payment_url'] ?? ($invoice['checkout_url'] ?? null);
        if (!is_string($url) || trim($url) === '') {
            return null;
        }
        $trimmed = trim($url);
        if (!str_starts_with($trimmed, 'https://')) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Construct a deterministic external order ID for full refund initiation.
     */
    public static function buildRefundExternalOrderId(string $transactionHash): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $transactionHash) ?: 'tx';

        return substr('craft-refund-' . $clean, 0, 200);
    }
}
