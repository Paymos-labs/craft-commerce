<?php

declare(strict_types=1);

/**
 * Zero-dependency PHP 8.2 test suite for paymos/craft-commerce.
 * Exercises PaymosMapper, PaymosResponse, Craft CMS 5 composer metadata,
 * SVG icon, CHANGELOG, PHP syntax, and paymos/php-sdk integration contracts.
 */

$root = dirname(__DIR__);

// Minimal interface stub so PaymosResponse can be tested without installing full Craft CMS vendor tree.
if (!interface_exists('craft\\commerce\\base\\RequestResponseInterface')) {
    eval('namespace craft\\commerce\\base; interface RequestResponseInterface {
        public function isSuccessful(): bool;
        public function isProcessing(): bool;
        public function isRedirect(): bool;
        public function getRedirectMethod(): string;
        public function getRedirectData(): array;
        public function getRedirectUrl(): string;
        public function getTransactionReference(): string;
        public function getCode(): string;
        public function getData(): mixed;
        public function getMessage(): string;
        public function redirect(): void;
    }');
}

// Autoload Paymos\ from sibling php-sdk if vendor/ is not installed
$vendorAutoload = $root . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    $sdkSrc = dirname($root) . '/php-sdk/src';
    spl_autoload_register(static function (string $class) use ($root, $sdkSrc): void {
        if (str_starts_with($class, 'Paymos\\CraftCommerce\\')) {
            $rel = str_replace('\\', '/', substr($class, strlen('Paymos\\CraftCommerce\\'))) . '.php';
            $path = $root . '/src/' . $rel;
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
        if (str_starts_with($class, 'Paymos\\')) {
            $rel = str_replace('\\', '/', substr($class, strlen('Paymos\\'))) . '.php';
            $path = $sdkSrc . '/' . $rel;
            if (is_file($path)) {
                require_once $path;
            }
        }
    });
}

use Paymos\CraftCommerce\responses\PaymosResponse;
use Paymos\CraftCommerce\services\PaymosMapper;
use Paymos\Webhook\WebhookVerifier;

function assert_eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(
            ($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assert_true(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function test_build_invoice_payload_canonical_decimal_and_products(): void
{
    $payload = PaymosMapper::buildInvoicePayload(
        projectId: 'proj_12345',
        amount: 49.90,
        currency: 'usdt',
        externalOrderId: 'tx_hash_abc',
        defaultNetwork: 'trc20',
        clientId: 'buyer@example.com',
        lineItems: [
            ['title' => 'Pro Plan', 'description' => 'Annual seat', 'quantity' => 1, 'unitAmount' => '49.90'],
        ]
    );

    assert_eq('proj_12345', $payload['project_id']);
    assert_eq('49.9', $payload['amount']);
    assert_eq('USDT', $payload['currency']);
    assert_eq('tx_hash_abc', $payload['external_order_id']);
    assert_eq('TRC20', $payload['network']);
    assert_eq('buyer@example.com', $payload['client_id']);
    assert_eq(1, count($payload['products']));
    assert_eq('Pro Plan', $payload['products'][0]['title']);
}

function test_build_invoice_payload_rejects_unknown_network(): void
{
    $threw = false;
    try {
        PaymosMapper::buildInvoicePayload('proj_1', '10.00', 'USDC', 'order_1', 'INVALID_NET');
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    assert_true($threw, 'Expected InvalidArgumentException on unsupported network');
}

function test_supported_networks_include_all_thirteen_canonical_chains(): void
{
    $expected = ['TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'BASE', 'TON', 'AVAX', 'SOL', 'NEAR', 'SUI', 'PLASMA'];
    foreach ($expected as $net) {
        assert_true(array_key_exists($net, PaymosMapper::SUPPORTED_NETWORKS), "Missing network {$net}");
    }
}

function test_map_invoice_outcomes(): void
{
    assert_eq('success', PaymosMapper::mapInvoiceOutcome('invoice.paid', 'paid'));
    assert_eq('success', PaymosMapper::mapInvoiceOutcome('invoice.paid_over', 'paid_over'));
    assert_eq('success', PaymosMapper::mapInvoiceOutcome(null, 'paid'));
    assert_eq('processing', PaymosMapper::mapInvoiceOutcome('invoice.confirming', 'confirming'));
    assert_eq('processing', PaymosMapper::mapInvoiceOutcome('invoice.awaiting_payment', 'awaiting_payment'));
    assert_eq('processing', PaymosMapper::mapInvoiceOutcome(null, 'awaiting_client'));
    assert_eq('failed', PaymosMapper::mapInvoiceOutcome('invoice.expired', 'expired'));
    assert_eq('failed', PaymosMapper::mapInvoiceOutcome('invoice.cancelled', 'cancelled'));
    assert_eq('failed', PaymosMapper::mapInvoiceOutcome('invoice.underpaid', 'underpaid'));
    assert_eq('ignore', PaymosMapper::mapInvoiceOutcome('invoice.paid_late', 'expired'));
}

function test_amount_guard_protects_against_mismatch(): void
{
    $invoice = [
        'id' => 'inv_1',
        'amount' => '100.00',
        'currency' => 'USDT',
        'order' => ['amount' => '100.00', 'currency' => 'USDT', 'external_id' => 'hash_1'],
    ];
    assert_true(PaymosMapper::isInvoiceSafeForTransaction($invoice, '100', 'USDT'));
    assert_true(!PaymosMapper::isInvoiceSafeForTransaction($invoice, '100.01', 'USDT'));
    assert_true(!PaymosMapper::isInvoiceSafeForTransaction($invoice, '100', 'USDC'));
}

function test_extract_checkout_url_requires_https(): void
{
    assert_eq(
        'https://checkout.paymos.io/inv_1',
        PaymosMapper::extractCheckoutUrl(['checkout_url' => 'https://checkout.paymos.io/inv_1'])
    );
    assert_eq(null, PaymosMapper::extractCheckoutUrl(['checkout_url' => 'http://insecure.example/inv_1']));
    assert_eq(null, PaymosMapper::extractCheckoutUrl([]));
}

function test_paymos_response_states(): void
{
    $redir = PaymosResponse::redirectTo('https://checkout.paymos.io/inv_9', 'inv_9', ['id' => 'inv_9']);
    assert_true($redir->isRedirect());
    assert_true(!$redir->isSuccessful());
    assert_eq('GET', $redir->getRedirectMethod());
    assert_eq('https://checkout.paymos.io/inv_9', $redir->getRedirectUrl());
    assert_eq('inv_9', $redir->getTransactionReference());

    $ok = PaymosResponse::success('inv_9', ['status' => 'paid']);
    assert_true($ok->isSuccessful());
    assert_true(!$ok->isRedirect());

    $proc = PaymosResponse::processing('inv_9', ['status' => 'confirming']);
    assert_true($proc->isProcessing());

    $err = PaymosResponse::error('Expired', 'inv_9');
    assert_true(!$err->isSuccessful() && !$err->isProcessing() && !$err->isRedirect());
}

function test_webhook_verifier_integration_with_php_sdk(): void
{
    $secret = 'whsec_test_craft_commerce_key';
    $body = json_encode([
        'event_id' => 'evt_1',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1765000000,
        'data' => ['id' => 'inv_42', 'status' => 'paid'],
    ], JSON_THROW_ON_ERROR);
    $ts = 1765000010;
    $sig = hash_hmac('sha256', "{$ts}.{$body}", $secret);
    $header = "t={$ts},v1=0000000000000000000000000000000000000000000000000000000000000000,v1={$sig}";

    $verifier = new WebhookVerifier($secret, 300);
    $decoded = $verifier->decodeVerifiedPayload($header, $body, $ts + 5);
    assert_eq('invoice.paid', $decoded['event_type']);
    assert_eq('inv_42', $decoded['data']['id']);
}

function test_craft_plugin_store_manifest_and_assets(): void
{
    $root = dirname(__DIR__);
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    assert_eq('paymos/craft-commerce', $composer['name']);
    assert_eq('craft-plugin', $composer['type']);
    assert_eq('MIT', $composer['license']);
    assert_eq('https://paymos.io', $composer['homepage']);
    assert_eq('https://paymos.io', $composer['extra']['developerUrl']);
    assert_eq('https://paymos.io/docs/overview', $composer['extra']['documentationUrl']);
    assert_eq('paymos-commerce', $composer['extra']['handle']);
    assert_eq('Paymos\\CraftCommerce\\Plugin', $composer['extra']['class']);
    assert_true(isset($composer['require']['craftcms/cms']));
    assert_true(isset($composer['require']['craftcms/commerce']));
    assert_true(isset($composer['require']['paymos/php-sdk']));

    $svg = (string) file_get_contents($root . '/src/icon.svg');
    assert_true(str_contains($svg, '<svg') && str_contains($svg, 'viewBox='), 'src/icon.svg must be valid SVG');
    assert_true(is_file($root . '/CHANGELOG.md'), 'CHANGELOG.md required by Craft Plugin Store');
    assert_true(is_file($root . '/LICENSE.md'), 'LICENSE.md required by Craft Plugin Store');
}

function test_refund_external_order_id_sanitization(): void
{
    $id = PaymosMapper::buildRefundExternalOrderId('abc/123:xyz');
    assert_eq('craft-refund-abc123xyz', $id);
}

$count = 0;
foreach (get_defined_functions()['user'] as $fn) {
    if (!str_starts_with($fn, 'test_')) {
        continue;
    }
    $fn();
    $count++;
    echo "PASS {$fn}\n";
}

echo "OK {$count} tests\n";
