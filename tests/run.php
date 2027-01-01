<?php

declare(strict_types=1);

/**
 * Comprehensive zero-dependency PHP 8.2+ test suite for paymos/craft-commerce.
 * Covers PaymosMapper, PaymosResponse, CraftEventStore, Plugin, Gateway end-to-end
 * (all C1–C6, H1–H6, M1–M5, L1–L2 requirements), Craft Plugin Store metadata,
 * and canonical sdk-conformance signing & webhook vectors.
 */

$root = dirname(__DIR__);

require_once __DIR__ . '/Stubs.php';

// Autoload Paymos\CraftCommerce\ and Paymos\ (from vendor/ or sibling php-sdk)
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

use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\commerce\models\payments\OffsitePaymentForm;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as CommercePlugin;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\Gateways;
use craft\events\RegisterComponentTypesEvent;
use craft\helpers\App;
use craft\web\Request;
use craft\web\Response;
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\CraftCommerce\gateways\Gateway;
use Paymos\CraftCommerce\Plugin;
use Paymos\CraftCommerce\responses\PaymosResponse;
use Paymos\CraftCommerce\services\CraftEventStore;
use Paymos\CraftCommerce\services\PaymosMapper;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Http\RequestSigner;
use Paymos\Http\TransportInterface;
use Paymos\Webhook\WebhookVerifier;
use yii\base\Event;

/**
 * Testable Gateway subclass that injects MockTransport and deterministic clock
 * while running the real Gateway::createClient() and credential checks.
 */
final class TestableGateway extends Gateway
{
    public ?TransportInterface $transport = null;
    public int $fixedNow = 1700000000;

    protected function createHttpTransport(): ?TransportInterface
    {
        return $this->transport;
    }

    protected function createClock(): ?callable
    {
        $now = $this->fixedNow;

        return static fn (): int => $now;
    }
}

function reset_env(): void
{
    Craft::$app = new TestCraftApp();
    Craft::resetLogs();
    CommercePlugin::getInstance()->getTransactions()->reset();
    App::$env = [];
    Event::reset();
}

function make_gateway(
    ?TransportInterface $transport = null,
    bool $sandbox = true,
    int $id = 7,
    string $projectId = 'prj_craft_1',
    ?string $webhookSecret = null,
    ?string $defaultNetwork = null,
    int $now = 1700000000
): TestableGateway {
    $gw = new TestableGateway();
    $gw->id = $id;
    $gw->setApiKey($sandbox ? 'pk_test_key' : 'pk_live_key');
    $gw->setApiSecret($sandbox ? 'sk_test_secret' : 'sk_live_secret');
    $gw->setProjectId($projectId);
    $gw->setWebhookSecret($webhookSecret ?? ($sandbox ? 'whsec_test_secret' : 'whsec_live_secret'));
    $gw->setDefaultNetwork($defaultNetwork);
    $gw->transport = $transport;
    $gw->fixedNow = $now;

    return $gw;
}

/**
 * @param array<string, mixed> $body
 */
function json_response(int $status, array $body): HttpResponse
{
    return new HttpResponse($status, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
}

/**
 * @param array<string, mixed> $payload
 * @return array{raw: string, signature: string}
 */
function sign_webhook(array $payload, string $secret = 'whsec_test_secret', int $ts = 1700000000): array
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $sig = hash_hmac('sha256', "{$ts}.{$raw}", $secret);

    return ['raw' => $raw, 'signature' => "t={$ts},v1={$sig}"];
}

function set_webhook_request(string $rawBody, string $signature): void
{
    $headers = $signature !== '' ? ['X-Webhook-Signature' => $signature] : [];
    Craft::$app->request = new Request($rawBody, $headers);
    Craft::$app->response = new Response();
}

function has_log(string $level, string $substring): bool
{
    foreach (Craft::$logs as $entry) {
        if ($entry['level'] === $level && str_contains($entry['message'], $substring)) {
            return true;
        }
    }

    return false;
}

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

/**
 * Assert that a webhook HTTP error response strictly conforms to Paymos's canonical
 * RFC 9457 ProblemDetails contract, even after Yii2's Response::prepare() runs.
 *
 * @param list<string> $forbiddenSubstrings
 * @return array{type: string, title: string, status: int, detail: string, code: string}
 */
function assert_problem_response(
    Response $res,
    int $expectedStatus,
    string $expectedCode,
    string $expectedTitle,
    array $forbiddenSubstrings = []
): array {
    $res->prepare();
    assert_eq($expectedStatus, $res->statusCode, 'ProblemDetails HTTP status');
    assert_eq(Response::FORMAT_RAW, $res->format, 'ProblemDetails must use FORMAT_RAW so Craft/Yii2 preserves Content-Type');
    assert_eq(null, $res->data, 'ProblemDetails must leave $data null under FORMAT_RAW');
    assert_eq('application/problem+json; charset=utf-8', $res->getHeaders()->get('Content-Type'), 'ProblemDetails Content-Type');
    assert_eq('nosniff', $res->getHeaders()->get('X-Content-Type-Options'), 'ProblemDetails X-Content-Type-Options');
    assert_eq('no-store', $res->getHeaders()->get('Cache-Control'), 'ProblemDetails Cache-Control');
    assert_true(is_string($res->content) && $res->content !== '', 'ProblemDetails must populate JSON $content');

    $decoded = json_decode($res->content, true, 512, JSON_THROW_ON_ERROR);
    assert_true(is_array($decoded), 'ProblemDetails body must be a JSON object');
    assert_eq(['type', 'title', 'status', 'detail', 'code'], array_keys($decoded), 'ProblemDetails exact canonical field set');
    assert_true(!array_key_exists('error', $decoded), 'Legacy "error" key must not exist');
    assert_eq('https://paymos.io/docs/errors/codes#' . $expectedCode, $decoded['type']);
    assert_eq($expectedTitle, $decoded['title']);
    assert_eq($expectedStatus, $decoded['status']);
    assert_eq($expectedCode, $decoded['code']);
    assert_true(is_string($decoded['detail']) && trim($decoded['detail']) !== '', 'ProblemDetails detail must be non-empty');

    foreach ($forbiddenSubstrings as $forbidden) {
        assert_true(!str_contains($res->content, $forbidden), "ProblemDetails leaked forbidden substring: {$forbidden}");
    }

    return $decoded;
}

// ── Conformance Vectors (plugins/sdk-conformance/contract.json) ───────────────

function test_conformance_post_signing_vector(): void
{
    $body = '{"amount":"10.00"}';
    $auth = RequestSigner::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices',
        '',
        $body
    );
    assert_eq('HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=', $auth);

    // Verify full Paymos\Client transport emits canonical Authorization & X-Request-Timestamp headers
    $transport = new MockTransport([json_response(201, ['invoice_id' => 'inv_vec'])]);
    $client = new Client(new ClientConfig('pk_test_key', 'sk_test_secret'), $transport, static fn () => 1700000000);
    $client->invoices()->create(['amount' => '10.00']);
    $req = $transport->requests()[0];
    assert_eq('1700000000', $req['headers']['X-Request-Timestamp']);
    assert_eq('HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=', $req['headers']['Authorization']);
}

function test_conformance_post_empty_body_signing_vector(): void
{
    $auth = RequestSigner::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
        '',
        ''
    );
    assert_eq('HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=', $auth);
}

function test_conformance_get_query_signing_vector(): void
{
    $auth = RequestSigner::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'GET',
        '/v1/invoices',
        '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
        ''
    );
    assert_eq('HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=', $auth);
}

function test_conformance_webhook_vector(): void
{
    $rawBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
    $header = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
    $verifier = new WebhookVerifier('whsec_test_secret', 300);
    $decoded = $verifier->decodeVerifiedPayload($header, $rawBody, 1700000000);
    assert_eq('evt_123', $decoded['event_id']);
    assert_eq('invoice.paid', $decoded['event_type']);
    assert_eq('inv_123', $decoded['data']['invoice_id']);
}

// ── C1: Unauthenticated Free Order Completion in completePurchase() ───────────

function test_c1_complete_purchase_never_returns_processing_for_open_or_confirming_states(): void
{
    foreach (['awaiting_client', 'awaiting_payment', 'underpaid_waiting', 'confirming'] as $status) {
        reset_env();
        $order = new Order();
        $order->totalPrice = 50.00;
        $order->currency = 'USD';
        $order->paymentCurrency = 'USD';

        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'hash_c1_' . $status;
        $tx->reference = 'inv_c1_' . $status;
        $tx->paymentAmount = 50.00;
        $tx->paymentCurrency = 'USD';
        $tx->setOrder($order);

        // Case 1: trusted payment_url present -> non-completing redirect (NOT processing!)
        $transport = new MockTransport([
            json_response(200, [
                'invoice_id' => $tx->reference,
                'project_id' => 'prj_craft_1',
                'status' => $status,
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/' . $tx->reference,
                'order' => ['external_id' => $tx->hash, 'amount' => '50.00', 'currency' => 'USD'],
            ]),
        ]);
        $gw = make_gateway($transport);
        $res = $gw->completePurchase($tx);
        assert_true(!$res->isProcessing(), "C1 violated: {$status} must NEVER return processing");
        assert_true(!$res->isSuccessful(), "C1 violated: {$status} must NEVER return success");
        assert_true($res->isRedirect(), "Expected non-completing redirect for {$status}");
        assert_eq('https://checkout.paymos.io/i/' . $tx->reference, $res->getRedirectUrl());

        // Case 2: no payment_url -> non-completing failure (NOT processing!)
        $transport2 = new MockTransport([
            json_response(200, [
                'invoice_id' => $tx->reference,
                'project_id' => 'prj_craft_1',
                'status' => $status,
                'is_test' => true,
                'order' => ['external_id' => $tx->hash, 'amount' => '50.00', 'currency' => 'USD'],
            ]),
        ]);
        $gw2 = make_gateway($transport2);
        $res2 = $gw2->completePurchase($tx);
        assert_true(!$res2->isProcessing(), "C1 violated without payment_url for {$status}");
        assert_true(!$res2->isSuccessful(), "C1 violated without payment_url for {$status}");
        assert_true(!$res2->isRedirect());
        assert_eq('Payment is not yet confirmed.', $res2->getMessage());
    }
}

function test_c1_complete_purchase_succeeds_only_on_verified_paid_or_paid_over(): void
{
    foreach (['paid', 'paid_over'] as $status) {
        reset_env();
        $order = new Order();
        $order->totalPrice = 25.50;
        $order->currency = 'USD';
        $order->paymentCurrency = 'USD';

        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'hash_ok_' . $status;
        $tx->reference = 'inv_ok_' . $status;
        $tx->paymentAmount = 25.50;
        $tx->paymentCurrency = 'USD';
        $tx->setOrder($order);

        $transport = new MockTransport([
            json_response(200, [
                'invoice_id' => $tx->reference,
                'project_id' => 'prj_craft_1',
                'status' => $status,
                'is_test' => true,
                'order' => ['external_id' => $tx->hash, 'amount' => '25.50', 'currency' => 'USD'],
            ]),
        ]);
        $res = make_gateway($transport)->completePurchase($tx);
        assert_true($res->isSuccessful(), "Expected success for verified {$status}");
        assert_eq($tx->reference, $res->getTransactionReference());
    }
}

// ── C2: Fiat Invoices & Canonical (asset, network) Compatibility ──────────────

function test_c2_fiat_invoices_always_omit_network(): void
{
    foreach (['USD', 'EUR', 'GBP', 'KWD', 'JPY'] as $fiat) {
        $payload = PaymosMapper::buildInvoicePayload(
            projectId: 'prj_123',
            amount: '49.90',
            currency: $fiat,
            externalOrderId: 'tx_fiat_' . $fiat,
            defaultNetwork: 'TRC20'
        );
        assert_true(!array_key_exists('network', $payload), "Fiat currency {$fiat} must omit network");
        assert_eq($fiat, $payload['currency']);
    }
}

function test_c2_crypto_asset_network_compatibility_and_unknown_network(): void
{
    $expectedNetworks = ['TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'BASE', 'TON', 'AVAX', 'SOL', 'NEAR', 'SUI', 'PLASMA'];
    foreach ($expectedNetworks as $net) {
        assert_true(array_key_exists($net, PaymosMapper::SUPPORTED_NETWORKS), "Missing network {$net}");
    }
    assert_eq(13, count(PaymosMapper::SUPPORTED_NETWORKS) - 1);

    // Valid pairs include network
    foreach ([
        ['USDT', 'TRC20'],
        ['USDT', 'PLASMA'],
        ['USDC', 'BASE'],
        ['USDC', 'SUI'],
        ['USD1', 'SOL'],
        ['DAI', 'ERC20'],
        ['XAUT', 'ERC20'],
    ] as [$asset, $net]) {
        $payload = PaymosMapper::buildInvoicePayload('prj_1', '10', $asset, 'ord_1', $net);
        assert_eq($net, $payload['network'] ?? null, "Expected {$asset}+{$net} to include network");
    }

    // Incompatible pairs omit network cleanly
    foreach ([
        ['USDC', 'TRC20'],
        ['USDT', 'BASE'],
        ['USDT', 'SUI'],
        ['XAUT', 'SOL'],
        ['DAI', 'POLYGON'],
        ['USD1', 'TRC20'],
    ] as [$asset, $net]) {
        $payload = PaymosMapper::buildInvoicePayload('prj_1', '10', $asset, 'ord_1', $net);
        assert_true(!array_key_exists('network', $payload), "Incompatible pair {$asset}+{$net} must omit network");
    }

    // Unknown network code throws InvalidArgumentException
    $threw = false;
    try {
        PaymosMapper::buildInvoicePayload('prj_1', '10.00', 'USDC', 'order_1', 'INVALID_NET');
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    assert_true($threw, 'Expected InvalidArgumentException on unknown network code');
}

// ── C3: Webhook Idempotency, Deduplication & Mutex Locking ────────────────────

function test_c3_get_transaction_hash_from_webhook(): void
{
    reset_env();
    $gw = make_gateway();

    // Invoice event -> order.external_id
    Craft::$app->request = new Request(json_encode([
        'event_type' => 'invoice.paid',
        'data' => ['invoice_id' => 'inv_1', 'order' => ['external_id' => 'tx_hash_99']],
    ], JSON_THROW_ON_ERROR));
    assert_eq('tx_hash_99', $gw->getTransactionHashFromWebhook());

    // Refund event -> parent hash parsed from deterministic craft_refund_{parentHash}
    Craft::$app->request = new Request(json_encode([
        'event_type' => 'withdrawal.completed',
        'data' => ['type' => 'refund', 'withdrawal_id' => 'wdr_1', 'external_order_id' => 'craft_refund_parent_tx_42'],
    ], JSON_THROW_ON_ERROR));
    assert_eq('parent_tx_42', $gw->getTransactionHashFromWebhook());

    // Oversized body -> null
    Craft::$app->request = new Request(str_repeat('a', Gateway::MAX_WEBHOOK_BODY_BYTES + 1));
    assert_eq(null, $gw->getTransactionHashFromWebhook());

    // Malformed / JSON list / unsafe chars -> null
    Craft::$app->request = new Request('[1,2,3]');
    assert_eq(null, $gw->getTransactionHashFromWebhook());
    Craft::$app->request = new Request('{"event_type":"invoice.paid","data":{"order":{"external_id":"bad/chars:!"}}}');
    assert_eq(null, $gw->getTransactionHashFromWebhook());
}

function test_c3_webhook_dedup_cache_flush_and_stale_terminal_protection(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->totalPrice = 100.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_c3_1';
    $tx->reference = 'inv_c3_1';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 100.00;
    $tx->paymentCurrency = 'USD';
    $tx->amount = 100.00;
    $tx->currency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);

    $liveInvoice = [
        'invoice_id' => 'inv_c3_1',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_c3_1', 'amount' => '100.00', 'currency' => 'USD'],
    ];

    $transport = new MockTransport([json_response(200, $liveInvoice)]);
    $gw = make_gateway($transport);

    $event1 = [
        'event_id' => 'evt_c3_paid_1',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $liveInvoice,
    ];
    $signed1 = sign_webhook($event1);
    set_webhook_request($signed1['raw'], $signed1['signature']);
    $res1 = $gw->processWebHook();
    assert_eq(200, $res1->statusCode);
    assert_eq('success', $res1->data['outcome']);
    assert_eq(1, count($txService->getChildrenByTransactionId((int) $tx->id)));
    assert_eq(1, $order->paidInfoUpdateCalls, 'saveTransaction updates paid info once (no redundant second call)');

    // Redelivery with same event_id -> deduplicated before any HTTP call
    set_webhook_request($signed1['raw'], $signed1['signature']);
    $res2 = $gw->processWebHook();
    assert_eq(200, $res2->statusCode);
    assert_true($res2->data['duplicate'] === true);
    assert_eq(1, count($txService->getChildrenByTransactionId((int) $tx->id)));
    assert_eq(1, count($transport->requests()));

    // Flush cache and redeliver with a brand-new event_id -> still blocked by isTransactionSuccessful()
    Craft::$app->cache->flush();
    $event2 = $event1;
    $event2['event_id'] = 'evt_c3_paid_2';
    $signed2 = sign_webhook($event2);
    set_webhook_request($signed2['raw'], $signed2['signature']);
    $res3 = $gw->processWebHook();
    assert_eq(200, $res3->statusCode);
    assert_eq('already_settled', $res3->data['status']);
    assert_eq(1, count($txService->getChildrenByTransactionId((int) $tx->id)));

    // Stale invoice.expired after settlement -> MUST NOT append STATUS_FAILED
    $staleExpired = [
        'event_id' => 'evt_c3_expired_stale',
        'event_type' => 'invoice.expired',
        'version' => 1,
        'occurred_at' => 1700000005,
        'data' => array_merge($liveInvoice, ['status' => 'expired']),
    ];
    $signed3 = sign_webhook($staleExpired);
    set_webhook_request($signed3['raw'], $signed3['signature']);
    $res4 = $gw->processWebHook();
    assert_eq(200, $res4->statusCode);
    assert_eq('already_settled', $res4->data['status']);
    assert_eq(1, count($txService->getChildrenByTransactionId((int) $tx->id)));
}

function test_c3_in_flight_event_returns_409_and_does_not_commit(): void
{
    reset_env();
    $gw = make_gateway();
    $event = [
        'event_id' => 'evt_inflight_1',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_1',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'h1', 'amount' => '10.00', 'currency' => 'USD'],
        ],
    ];
    // Pre-acquire the in-flight lock to simulate a concurrent worker
    Craft::$app->mutex->acquire(CraftEventStore::lockName('evt_inflight_1'), 0);
    $signed = sign_webhook($event);
    set_webhook_request($signed['raw'], $signed['signature']);
    $res = $gw->processWebHook();
    assert_problem_response($res, 409, 'webhook_event_in_progress', 'Conflict', ['evt_inflight_1']);
    assert_true(!(new CraftEventStore())->isCommitted('evt_inflight_1'));
}

// ── C4: Reverse Verification, Isolation, Cart Mutation & Invoice Replacement ──

function test_c4_gateway_isolation_rejects_foreign_transactions(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->totalPrice = 20.00;

    $foreignTx = new Transaction();
    $foreignTx->gatewayId = 999; // Different gateway!
    $foreignTx->hash = 'foreign_tx_hash';
    $foreignTx->reference = 'inv_foreign_1';
    $foreignTx->status = TransactionRecord::STATUS_REDIRECT;
    $foreignTx->paymentAmount = 20.00;
    $foreignTx->paymentCurrency = 'USD';
    $foreignTx->setOrder($order);
    $txService->add($foreignTx);

    $transport = new MockTransport([]);
    $gw = make_gateway($transport, id: 7);

    // completePurchase rejects without making any HTTP call
    $completeRes = $gw->completePurchase($foreignTx);
    assert_true(!$completeRes->isSuccessful());
    assert_eq('gateway_mismatch', $completeRes->getCode());
    assert_eq(0, count($transport->requests()));

    // refund rejects without making any HTTP call
    $refundRes = $gw->refund($foreignTx);
    assert_true(!$refundRes->isSuccessful());
    assert_eq('gateway_mismatch', $refundRes->getCode());
    assert_eq(0, count($transport->requests()));

    // transactionSupportsRefund returns false
    assert_true(!$gw->transactionSupportsRefund($foreignTx));

    // processWebHook rejects with 403 and does not commit event_id
    $event = [
        'event_id' => 'evt_foreign_gw',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_foreign_1',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'foreign_tx_hash', 'amount' => '20.00', 'currency' => 'USD'],
        ],
    ];
    $signed = sign_webhook($event);
    set_webhook_request($signed['raw'], $signed['signature']);
    $whRes = $gw->processWebHook();
    assert_problem_response($whRes, 403, 'gateway_mismatch', 'Forbidden', ['foreign_tx_hash']);
    assert_eq(0, count($transport->requests()));
}

function test_c4_reverse_verification_rejects_sandbox_live_and_project_mismatch(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->totalPrice = 40.00;

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_env_1';
    $tx->reference = 'inv_env_1';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 40.00;
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);

    // Production gateway receives a Sandbox (is_test: true) invoice -> MUST REJECT!
    $sandboxInvoice = [
        'invoice_id' => 'inv_env_1',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_env_1', 'amount' => '40.00', 'currency' => 'USD'],
    ];
    $gwLive = make_gateway(new MockTransport([
        json_response(200, $sandboxInvoice),
        json_response(200, $sandboxInvoice),
    ]), sandbox: false);

    $resComplete = $gwLive->completePurchase($tx);
    assert_true(!$resComplete->isSuccessful());
    assert_eq('environment_mismatch', $resComplete->getCode());

    $signed = sign_webhook([
        'event_id' => 'evt_sandbox_into_live',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $sandboxInvoice,
    ], 'whsec_live_secret');
    set_webhook_request($signed['raw'], $signed['signature']);
    $resWh = $gwLive->processWebHook();
    assert_eq(200, $resWh->statusCode, 'Permanent environment_mismatch must return HTTP 200 to stop 16h retries');
    assert_eq('manual_review', $resWh->data['outcome']);
    assert_eq('environment_mismatch_manual_review', $resWh->data['status']);
    assert_true((new CraftEventStore())->isCommitted('evt_sandbox_into_live'));
    assert_true(has_log('warning', 'manual merchant review required'));
    assert_true(!$txService->isTransactionSuccessful($tx));

    // Wrong project_id -> rejected in completePurchase too
    $wrongProjectInvoice = array_merge($sandboxInvoice, ['is_test' => false, 'project_id' => 'prj_OTHER']);
    $gwLive2 = make_gateway(new MockTransport([json_response(200, $wrongProjectInvoice)]), sandbox: false);
    $resProj = $gwLive2->completePurchase($tx);
    assert_true(!$resProj->isSuccessful());
    assert_eq('project_mismatch', $resProj->getCode());
}

function test_c4_cart_mutation_refuses_settlement_in_both_complete_purchase_and_webhook(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';
    // Buyer originally created a $10 invoice, then mutated the cart up to $100!
    $order->totalPrice = 100.00;
    $order->outstandingBalance = 100.00;

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_cart_mut';
    $tx->reference = 'inv_cart_mut';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 10.00; // stale transaction amount
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);

    $paidCheapInvoice = [
        'invoice_id' => 'inv_cart_mut',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_cart_mut', 'amount' => '10.00', 'currency' => 'USD'],
    ];

    $gw = make_gateway(new MockTransport([
        json_response(200, $paidCheapInvoice),
        json_response(200, $paidCheapInvoice),
    ]));

    // completePurchase MUST refuse!
    $cpRes = $gw->completePurchase($tx);
    assert_true(!$cpRes->isSuccessful());
    assert_true(!$cpRes->isProcessing());
    assert_eq('amount_mismatch', $cpRes->getCode());
    assert_true(has_log('error', 'Manual review required'));

    // Webhook MUST also refuse and NOT save STATUS_SUCCESS!
    Craft::resetLogs();
    $signed = sign_webhook([
        'event_id' => 'evt_cart_mut_1',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $paidCheapInvoice,
    ]);
    set_webhook_request($signed['raw'], $signed['signature']);
    $whRes = $gw->processWebHook();
    assert_eq(200, $whRes->statusCode);
    assert_eq('amount_mismatch_manual_review', $whRes->data['status']);
    assert_true(!$txService->isTransactionSuccessful($tx), 'Cart-mutated order MUST NOT be settled');
    assert_true(has_log('error', 'Manual review required'));
}

function test_c4_purchase_cancels_prior_open_invoice_and_fails_closed_when_unclosable(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 42;
    $order->reference = 'ORD-42';
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';
    $order->totalPrice = 75.00;

    $prior = new Transaction();
    $prior->gatewayId = 7;
    $prior->hash = 'tx_old_42';
    $prior->reference = 'inv_old_42';
    $prior->status = TransactionRecord::STATUS_REDIRECT;
    $prior->paymentAmount = 50.00;
    $prior->paymentCurrency = 'USD';
    $prior->setOrder($order);
    $txService->add($prior);

    $newTx = new Transaction();
    $newTx->gatewayId = 7;
    $newTx->hash = 'tx_new_42';
    $newTx->paymentAmount = 75.00;
    $newTx->paymentCurrency = 'USD';
    $newTx->setOrder($order);

    // Case 1: Prior invoice cancels cleanly -> new invoice created!
    $transport = new MockTransport([
        json_response(200, ['invoice_id' => 'inv_old_42', 'status' => 'cancelled']),
        json_response(201, [
            'invoice_id' => 'inv_new_42',
            'status' => 'awaiting_client',
            'payment_url' => 'https://checkout.paymos.io/i/inv_new_42',
        ]),
    ]);
    $gw = make_gateway($transport);
    $res = $gw->purchase($newTx, new OffsitePaymentForm());
    assert_true($res->isRedirect());
    assert_eq('inv_new_42', $res->getTransactionReference());
    assert_eq(2, count($transport->requests()));
    assert_true(str_ends_with($transport->requests()[0]['url'], '/v1/invoices/inv_old_42/cancel'));
    $cancelBody = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq('superseded_by_new_checkout', $cancelBody['reason']);

    // Case 2: Prior invoice is confirming (409 on cancel + GET returns confirming) -> FAIL CLOSED, no new invoice!
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $prior2 = new Transaction();
    $prior2->gatewayId = 7;
    $prior2->hash = 'tx_old_43';
    $prior2->reference = 'inv_old_43';
    $prior2->status = TransactionRecord::STATUS_REDIRECT;
    $prior2->paymentAmount = 50.00;
    $prior2->paymentCurrency = 'USD';
    $prior2->setOrder($order);
    $txService->add($prior2);

    $transport2 = new MockTransport([
        json_response(409, [
            'type' => 'about:blank',
            'title' => 'Conflict',
            'status' => 409,
            'detail' => 'Invoice cannot be cancelled.',
            'code' => 'invoice_cannot_be_cancelled',
        ]),
        json_response(200, ['invoice_id' => 'inv_old_43', 'status' => 'confirming']),
    ]);
    $gw2 = make_gateway($transport2);
    $res2 = $gw2->purchase($newTx, new OffsitePaymentForm());
    assert_true(!$res2->isRedirect() && !$res2->isSuccessful());
    assert_eq('previous_invoice_open', $res2->getCode());
    assert_eq(2, count($transport2->requests()), 'Must NOT call POST /v1/invoices when prior invoice is still open');
}

// ── C5: SSRF Pinning & Strict Checkout URL Validation ─────────────────────────

function test_c5_ssrf_api_base_url_blocked_in_rules_and_runtime(): void
{
    reset_env();
    $badUrls = [
        'http://169.254.169.254',
        'http://api.paymos.io',
        'https://evil.example',
        'https://api.paymos.io@evil.example',
        'https://api.paymos.io:8443',
        'https://api.paymos.io/v2',
        'https://api.paymos.io?foo=bar',
        'https://api.paymos.io#frag',
    ];

    foreach ($badUrls as $bad) {
        assert_true(!PaymosMapper::isAllowedApiBaseUrl($bad), "Should reject baseUrl: {$bad}");

        $transport = new MockTransport([]);
        $gw = make_gateway($transport);
        $gw->setApiBaseUrl($bad);
        assert_true(!$gw->validate(), "Gateway::validate() must reject baseUrl: {$bad}");
        assert_true($gw->getErrors('apiBaseUrl') !== []);

        // Runtime defense-in-depth: purchase() must fail WITHOUT issuing any HTTP request
        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'tx_ssrf';
        $tx->paymentAmount = 10.00;
        $tx->paymentCurrency = 'USD';
        $res = $gw->purchase($tx, new OffsitePaymentForm());
        assert_true(!$res->isRedirect() && !$res->isSuccessful());
        assert_eq(0, count($transport->requests()), "Zero HTTP requests may leave for untrusted baseUrl {$bad}");
    }

    assert_true(PaymosMapper::isAllowedApiBaseUrl('https://api.paymos.io'));
    assert_true(PaymosMapper::isAllowedApiBaseUrl('https://api.paymos.io:443'));
    assert_true(PaymosMapper::isAllowedApiBaseUrl('https://api.paymos.io/'));
}

function test_c5_extract_checkout_url_strictly_pins_canonical_payment_url(): void
{
    assert_eq(
        'https://checkout.paymos.io/i/inv_1',
        PaymosMapper::extractCheckoutUrl(['payment_url' => 'https://checkout.paymos.io/i/inv_1'])
    );
    assert_eq(
        'https://checkout.paymos.io:443/i/inv_1',
        PaymosMapper::extractCheckoutUrl(['payment_url' => 'https://checkout.paymos.io:443/i/inv_1'])
    );

    // Retired checkout_url fallback is dropped
    assert_eq(null, PaymosMapper::extractCheckoutUrl(['checkout_url' => 'https://checkout.paymos.io/i/inv_1']));

    // Open redirect / smuggling vectors rejected
    foreach ([
        'http://checkout.paymos.io/i/inv_1',
        'https://evil.example/i/inv_1',
        'https://checkout.paymos.io.evil.example/i/inv_1',
        'https://checkout.paymos.io@evil.example/i/inv_1',
        'https://user:pass@checkout.paymos.io/i/inv_1',
        'https://checkout.paymos.io:8443/i/inv_1',
        ' https://checkout.paymos.io/i/inv_1',
        "https://checkout.paymos.io/i/inv_1\r\nX-Injected: 1",
        "https://checkout.paymos.io/i/inv_1\x00",
        'javascript:alert(1)',
    ] as $bad) {
        assert_eq(null, PaymosMapper::extractCheckoutUrl(['payment_url' => $bad]), "Must reject payment_url: {$bad}");
    }
}

// ── C6: Refund Webhooks (withdrawal.*) & Unrelated Event Dispatch ─────────────

function test_c6_refund_webhooks_completed_failed_cancelled_rewound_and_isolation(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->totalPrice = 50.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $purchaseTx = new Transaction();
    $purchaseTx->gatewayId = 7;
    $purchaseTx->hash = 'tx_buy_50';
    $purchaseTx->reference = 'inv_buy_50';
    $purchaseTx->type = TransactionRecord::TYPE_PURCHASE;
    $purchaseTx->status = TransactionRecord::STATUS_SUCCESS;
    $purchaseTx->amount = 50.00;
    $purchaseTx->paymentAmount = 50.00;
    $purchaseTx->currency = 'USD';
    $purchaseTx->paymentCurrency = 'USD';
    $purchaseTx->setOrder($order);
    $txService->add($purchaseTx);

    $refundTx = $txService->createTransaction(null, $purchaseTx, TransactionRecord::TYPE_REFUND);
    $refundTx->status = TransactionRecord::STATUS_PROCESSING;
    $refundTx->reference = 'wdr_ref_50';
    $txService->add($refundTx);

    assert_eq(50.0, $txService->refundableAmountForTransaction($purchaseTx));

    $liveRefund = [
        'withdrawal_id' => 'wdr_ref_50',
        'invoice_id' => 'inv_buy_50',
        'mode' => 'full',
        'external_order_id' => 'craft_refund_tx_buy_50',
        'status' => 'completed',
        'is_test' => true,
        'amount' => '50.00',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'destination_address' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'type' => 'refund',
        'project_id' => 'prj_craft_1',
    ];
    $liveInvoice = [
        'invoice_id' => 'inv_buy_50',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_buy_50', 'amount' => '50.00', 'currency' => 'USD'],
    ];

    $transport = new MockTransport([
        json_response(200, $liveRefund),
        json_response(200, $liveInvoice),
    ]);
    $gw = make_gateway($transport);

    $signed = sign_webhook([
        'event_id' => 'evt_ref_done_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $liveRefund,
    ]);
    set_webhook_request($signed['raw'], $signed['signature']);
    $res = $gw->processWebHook();
    assert_eq(200, $res->statusCode);
    assert_eq('refund_completed', $res->data['outcome']);
    assert_eq(TransactionRecord::STATUS_SUCCESS, $purchaseTx->status, 'Purchase tx must remain untouched');
    assert_eq(0.0, $txService->refundableAmountForTransaction($purchaseTx), 'Craft refundableAmountForTransaction must drop to 0');
    assert_true(!$gw->transactionSupportsRefund($purchaseTx));

    // Rewound refund -> records STATUS_FAILED audit child and logs Craft::error
    $rewoundRefund = array_merge($liveRefund, ['status' => 'signed']);
    $gwRewind = make_gateway(new MockTransport([
        json_response(200, $rewoundRefund),
        json_response(200, $liveInvoice),
    ]));
    Craft::resetLogs();
    $signedRewind = sign_webhook([
        'event_id' => 'evt_ref_rewind_1',
        'event_type' => 'withdrawal.completion_rewound',
        'version' => 1,
        'occurred_at' => 1700000010,
        'data' => $rewoundRefund,
    ]);
    set_webhook_request($signedRewind['raw'], $signedRewind['signature']);
    $resRewind = $gwRewind->processWebHook();
    assert_eq(200, $resRewind->statusCode);
    assert_eq('refund_failed', $resRewind->data['outcome']);
    assert_true(has_log('error', 'rewound'));

    // Cancelled refund on a separate order marks STATUS_FAILED
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $p2 = new Transaction();
    $p2->gatewayId = 7;
    $p2->hash = 'tx_buy_60';
    $p2->reference = 'inv_buy_60';
    $p2->type = TransactionRecord::TYPE_PURCHASE;
    $p2->status = TransactionRecord::STATUS_SUCCESS;
    $p2->amount = 60.00;
    $p2->paymentAmount = 60.00;
    $p2->setOrder($order);
    $txService->add($p2);
    $r2 = $txService->createTransaction(null, $p2, TransactionRecord::TYPE_REFUND);
    $r2->status = TransactionRecord::STATUS_PROCESSING;
    $r2->reference = 'wdr_ref_60';
    $txService->add($r2);

    $cancelledRefund = array_merge($liveRefund, [
        'withdrawal_id' => 'wdr_ref_60',
        'invoice_id' => 'inv_buy_60',
        'external_order_id' => 'craft_refund_tx_buy_60',
        'status' => 'cancelled',
    ]);
    $inv60 = array_merge($liveInvoice, ['invoice_id' => 'inv_buy_60', 'order' => ['external_id' => 'tx_buy_60', 'amount' => '60.00', 'currency' => 'USD']]);
    $gwCancel = make_gateway(new MockTransport([
        json_response(200, $cancelledRefund),
        json_response(200, $inv60),
    ]));
    $signedCancel = sign_webhook([
        'event_id' => 'evt_ref_cancel_60',
        'event_type' => 'withdrawal.cancelled',
        'version' => 1,
        'occurred_at' => 1700000020,
        'data' => $cancelledRefund,
    ]);
    set_webhook_request($signedCancel['raw'], $signedCancel['signature']);
    $resCancel = $gwCancel->processWebHook();
    assert_eq(200, $resCancel->statusCode);
    assert_eq('refund_failed', $resCancel->data['outcome']);
    assert_eq(60.0, $txService->refundableAmountForTransaction($p2));
    assert_true($gwCancel->transactionSupportsRefund($p2), 'After clean cancelled refund, merchant can retry refund');
}

function test_c6_non_refund_withdrawals_and_payment_channels_ignored(): void
{
    reset_env();
    $transport = new MockTransport([]);
    $gw = make_gateway($transport);

    foreach ([
        [
            'event_id' => 'evt_payout_1',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => ['withdrawal_id' => 'wdr_payout_1', 'status' => 'completed', 'amount' => '100.00', 'currency' => 'USDT'],
        ],
        [
            'event_id' => 'evt_pcd_1',
            'event_type' => 'payment_channel.deposit.confirmed',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => ['id' => 'pcd_1', 'status' => 'confirmed', 'gross' => '10.00', 'currency' => 'USDT'],
        ],
    ] as $evt) {
        $signed = sign_webhook($evt);
        set_webhook_request($signed['raw'], $signed['signature']);
        $res = $gw->processWebHook();
        assert_eq(200, $res->statusCode);
        assert_eq('ignored', $res->data['outcome']);
    }
    assert_eq(0, count($transport->requests()));
}

// ── H1 & H2: Free $0 Items, Multi-Currency products[] & Decimal Precision ─────

function test_h1_free_zero_line_item_and_multicurrency_products_omission(): void
{
    reset_env();

    // Free $0 item in matching currency -> included with unit_amount = "0"
    $order = new Order();
    $order->id = 10;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';
    $order->totalPrice = 20.00;
    $order->lineItems = [
        new LineItem('Main Item', 1, '20.00'),
        new LineItem('Free Bonus Sticker', 1, 0),
    ];

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_free_item';
    $tx->paymentAmount = '20.00';
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);

    $transport = new MockTransport([
        json_response(201, ['invoice_id' => 'inv_free', 'status' => 'awaiting_client', 'payment_url' => 'https://checkout.paymos.io/i/inv_free']),
        json_response(201, ['invoice_id' => 'inv_fx', 'status' => 'awaiting_client', 'payment_url' => 'https://checkout.paymos.io/i/inv_fx']),
    ]);
    $gw = make_gateway($transport);
    $res = $gw->purchase($tx, new OffsitePaymentForm());
    assert_true($res->isRedirect());
    $sent1 = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq(2, count($sent1['products']));
    assert_eq('0', $sent1['products'][1]['unit_amount']);

    // Multi-currency order (order in EUR, payment in USD) -> products[] MUST be omitted!
    $fxOrder = new Order();
    $fxOrder->id = 11;
    $fxOrder->currency = 'EUR';
    $fxOrder->paymentCurrency = 'USD';
    $fxOrder->totalPrice = 20.00;
    $fxOrder->lineItems = [new LineItem('Euro Item', 1, '20.00')];

    $fxTx = new Transaction();
    $fxTx->gatewayId = 7;
    $fxTx->hash = 'tx_fx_item';
    $fxTx->paymentAmount = '22.00';
    $fxTx->paymentCurrency = 'USD';
    $fxTx->setOrder($fxOrder);

    $res2 = $gw->purchase($fxTx, new OffsitePaymentForm());
    assert_true($res2->isRedirect());
    $sent2 = json_decode($transport->requests()[1]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_true(!array_key_exists('products', $sent2), 'Multi-currency order must omit products[]');
}

function test_h2_decimal_precision_kwd_bhd_omr_jpy_and_xaut(): void
{
    assert_eq('12.345', PaymosMapper::buildInvoicePayload('prj_1', 12.345, 'KWD', 'ord_kwd')['amount']);
    assert_eq('5.125', PaymosMapper::buildInvoicePayload('prj_1', '5.125', 'BHD', 'ord_bhd')['amount']);
    assert_eq('0.755', PaymosMapper::buildInvoicePayload('prj_1', 0.755, 'OMR', 'ord_omr')['amount']);
    assert_eq('1500', PaymosMapper::buildInvoicePayload('prj_1', 1500.0, 'JPY', 'ord_jpy')['amount']);
    assert_eq('0.004', PaymosMapper::buildInvoicePayload('prj_1', 0.004, 'XAUT', 'ord_xaut1')['amount']);
    assert_eq('0.000125', PaymosMapper::buildInvoicePayload('prj_1', 0.000125, 'XAUT', 'ord_xaut2')['amount']);
    assert_eq('0.000001', PaymosMapper::buildInvoicePayload('prj_1', 0.000001, 'XAUT', 'ord_xaut3')['amount']);
    assert_eq('0', PaymosMapper::formatNonNegativeDecimalAmount('0.00', 2));
    assert_eq('0', PaymosMapper::formatNonNegativeDecimalAmount(0, 2));
}

// ── H3: Deterministic Refund Key & Concurrent Refund Guard ────────────────────

function test_h3_deterministic_refund_key_and_concurrent_guard(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $parent = new Transaction();
    $parent->gatewayId = 7;
    $parent->hash = 'parent_hash_777';
    $parent->reference = 'inv_777';
    $parent->type = TransactionRecord::TYPE_PURCHASE;
    $parent->status = TransactionRecord::STATUS_SUCCESS;
    $parent->paymentAmount = 30.00;
    $parent->paymentCurrency = 'USD';
    $txService->add($parent);

    // Two retries with different child refund hashes -> SAME external_order_id!
    $child1 = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $child1->hash = 'attempt_hash_1';
    $child2 = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $child2->hash = 'attempt_hash_2';

    $paidInvoice777 = [
        'invoice_id' => 'inv_777',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'parent_hash_777', 'amount' => '30.00', 'currency' => 'USD'],
    ];
    $transport = new MockTransport([
        json_response(200, $paidInvoice777),
        json_response(201, ['withdrawal_id' => 'wdr_777', 'invoice_id' => 'inv_777', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => true]),
        json_response(200, $paidInvoice777),
        json_response(200, ['withdrawal_id' => 'wdr_777', 'invoice_id' => 'inv_777', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => true]),
    ]);
    $gw = make_gateway($transport);

    $r1 = $gw->refund($child1);
    assert_true($r1->isProcessing());
    assert_eq('wdr_777', $r1->getTransactionReference());

    $r2 = $gw->refund($child2);
    assert_true($r2->isProcessing());

    assert_eq('GET', $transport->requests()[0]['method']);
    assert_true(str_ends_with($transport->requests()[0]['url'], '/v1/invoices/inv_777'));
    assert_eq('POST', $transport->requests()[1]['method']);
    assert_eq('GET', $transport->requests()[2]['method']);
    assert_eq('POST', $transport->requests()[3]['method']);
    $b1 = json_decode($transport->requests()[1]['body'], true, 512, JSON_THROW_ON_ERROR);
    $b2 = json_decode($transport->requests()[3]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq('craft_refund_parent_hash_777', $b1['external_order_id']);
    assert_eq($b1['external_order_id'], $b2['external_order_id']);
    assert_true(strlen($b1['external_order_id']) <= 200);

    // Once saved as STATUS_PROCESSING, transactionSupportsRefund() blocks concurrent refunds!
    $child1->status = TransactionRecord::STATUS_PROCESSING;
    $child1->reference = 'wdr_777';
    $txService->add($child1);
    assert_true(!$gw->transactionSupportsRefund($parent));
    $blocked = $gw->refund($child2);
    assert_true(!$blocked->isSuccessful() && !$blocked->isProcessing());
    assert_eq('refund_already_exists', $blocked->getCode());
}

// ── H4: Unmatched Webhook 409 & saveTransaction Failure 500 ───────────────────

function test_h4_unmatched_webhook_returns_409_and_save_failure_returns_500(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $gw = make_gateway();

    // Unmatched invoice webhook -> 409 (and NOT committed so retry succeeds!)
    $event = [
        'event_id' => 'evt_race_409',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_race_1',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'tx_race_1', 'amount' => '15.00', 'currency' => 'USD'],
        ],
    ];
    $signed = sign_webhook($event);
    set_webhook_request($signed['raw'], $signed['signature']);
    $res409 = $gw->processWebHook();
    assert_problem_response($res409, 409, 'transaction_not_found', 'Conflict');
    assert_true(!(new CraftEventStore())->isCommitted('evt_race_409'));

    // Now the redirect transaction commits; simulate DB save failure -> 500 & NOT committed!
    $order = new Order();
    $order->totalPrice = 15.00;
    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_race_1';
    $tx->reference = 'inv_race_1';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 15.00;
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);
    $txService->failNextSave = true;

    $gw2 = make_gateway(new MockTransport([
        json_response(200, $event['data']),
        json_response(200, $event['data']),
    ]));
    set_webhook_request($signed['raw'], $signed['signature']);
    $res500 = $gw2->processWebHook();
    assert_problem_response($res500, 500, 'transaction_persistence_failed', 'Internal Server Error');
    assert_true(has_log('error', 'Failed to save'));
    assert_true(!(new CraftEventStore())->isCommitted('evt_race_409'));

    // Retry after DB recovers -> succeeds 200 and commits!
    set_webhook_request($signed['raw'], $signed['signature']);
    $res200 = $gw2->processWebHook();
    assert_eq(200, $res200->statusCode);
    assert_true($txService->isTransactionSuccessful($tx));
    assert_true((new CraftEventStore())->isCommitted('evt_race_409'));
}

// ── H5: Settings Validation Rules ─────────────────────────────────────────────

function test_h5_settings_validation_rules(): void
{
    reset_env();

    // Valid sandbox config
    $valid = make_gateway();
    assert_true($valid->validate(), 'Valid sandbox gateway must pass validation');

    // Payout rk_* key rejected
    $payoutKey = make_gateway();
    $payoutKey->setApiKey('rk_live_payout123');
    assert_true(!$payoutKey->validate());
    assert_true($payoutKey->getErrors('apiKey') !== []);

    // Mismatched pk_test_ + sk_live_ rejected
    $mismatch = make_gateway();
    $mismatch->setApiKey('pk_test_abc');
    $mismatch->setApiSecret('sk_live_xyz');
    assert_true(!$mismatch->validate());
    assert_true($mismatch->getErrors('apiSecret') !== []);

    // UUID projectId rejected (must be prj_*)
    $uuidProj = make_gateway();
    $uuidProj->setProjectId('550e8400-e29b-41d4-a716-446655440000');
    assert_true(!$uuidProj->validate());
    assert_true($uuidProj->getErrors('projectId') !== []);

    // Invalid webhookSecret prefix rejected
    $badWh = make_gateway();
    $badWh->setWebhookSecret('secret_without_prefix');
    assert_true(!$badWh->validate());
    assert_true($badWh->getErrors('webhookSecret') !== []);

    // Invalid defaultNetwork rejected
    $badNet = make_gateway();
    $badNet->setDefaultNetwork('DOGECOIN');
    assert_true(!$badNet->validate());
    assert_true($badNet->getErrors('defaultNetwork') !== []);
}

// ── H6: Safe Exception Handling ───────────────────────────────────────────────

function test_h6_exceptions_return_safe_failure_with_canonical_code(): void
{
    reset_env();
    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_err_1';
    $tx->reference = 'inv_err_1';
    $tx->paymentAmount = 10.00;
    $tx->paymentCurrency = 'USD';

    $apiErrResp = json_response(429, [
        'type' => 'about:blank',
        'title' => 'Too Many Requests',
        'status' => 429,
        'detail' => 'Internal rate bucket detail should stay in logs.',
        'code' => 'rate_limit_exceeded',
    ]);
    $gw = make_gateway(new MockTransport([$apiErrResp, $apiErrResp, $apiErrResp]));

    $r1 = $gw->purchase($tx, new OffsitePaymentForm());
    assert_true(!$r1->isSuccessful() && !$r1->isRedirect());
    assert_eq('rate_limit_exceeded', $r1->getCode());
    assert_true(!str_contains($r1->getMessage(), 'Internal rate bucket'));

    $r2 = $gw->completePurchase($tx);
    assert_true(!$r2->isSuccessful() && !$r2->isProcessing());
    assert_eq('rate_limit_exceeded', $r2->getCode());
    assert_true(!str_contains($r2->getMessage(), 'Internal rate bucket'));

    $r3 = $gw->refund($tx);
    assert_true(!$r3->isSuccessful() && !$r3->isProcessing());
    assert_eq('rate_limit_exceeded', $r3->getCode());
    assert_true(!str_contains($r3->getMessage(), 'Internal rate bucket'));

    // Generic Throwable (transport crash) also caught cleanly
    $throwingTransport = new class implements TransportInterface {
        public function request($method, $url, array $headers, $body, $timeoutSeconds)
        {
            throw new \RuntimeException('Sensitive socket trace 10.0.0.5');
        }
    };
    $gwCrash = make_gateway($throwingTransport);
    $r4 = $gwCrash->completePurchase($tx);
    assert_eq('gateway_error', $r4->getCode());
    assert_true(!str_contains($r4->getMessage(), '10.0.0.5'));
    assert_true(has_log('error', '10.0.0.5'));
}

// ── M1, M2, M4, L1, L2 ────────────────────────────────────────────────────────

function test_m1_parse_env_bool_and_null_safe_under_strict_types(): void
{
    reset_env();
    App::$env = [
        'PAYMOS_API_KEY' => false,
        'PAYMOS_API_SECRET' => true,
        'PAYMOS_PROJECT_ID' => null,
        'PAYMOS_WEBHOOK_SECRET' => false,
        'PAYMOS_NETWORK' => false,
        'PAYMOS_BASE_URL' => true,
    ];

    $gw = new Gateway();
    $gw->setApiKey('$PAYMOS_API_KEY');
    $gw->setApiSecret('$PAYMOS_API_SECRET');
    $gw->setProjectId('$PAYMOS_PROJECT_ID');
    $gw->setWebhookSecret('$PAYMOS_WEBHOOK_SECRET');
    $gw->setDefaultNetwork('$PAYMOS_NETWORK');
    $gw->setApiBaseUrl('$PAYMOS_BASE_URL');

    assert_eq(null, $gw->getApiKey());
    assert_eq(null, $gw->getApiSecret());
    assert_eq(null, $gw->getProjectId());
    assert_eq(null, $gw->getWebhookSecret());
    assert_eq(null, $gw->getDefaultNetwork());
    assert_eq('https://api.paymos.io', $gw->getApiBaseUrl());
}

function test_m2_webhook_status_codes_and_canonical_fields_only(): void
{
    reset_env();
    $gw = make_gateway();

    // 413 on > 1 MiB body (even with missing signature!)
    set_webhook_request(str_repeat('x', Gateway::MAX_WEBHOOK_BODY_BYTES + 1), '');
    assert_problem_response($gw->processWebHook(), 413, 'payload_too_large', 'Payload Too Large');

    // 401 on missing signature
    set_webhook_request('{}', '');
    assert_problem_response($gw->processWebHook(), 401, 'missing_webhook_signature', 'Unauthorized');

    // 401 on invalid signature
    set_webhook_request('{}', 't=1700000000,v1=0000000000000000000000000000000000000000000000000000000000000000');
    assert_problem_response($gw->processWebHook(), 401, 'invalid_webhook_signature', 'Unauthorized');

    // 401 on timestamp skew (> 300s)
    $skewed = sign_webhook(['event_id' => 'evt_skew', 'event_type' => 'invoice.paid', 'version' => 1, 'occurred_at' => 1700000000, 'data' => []], 'whsec_test_secret', 1699999000);
    set_webhook_request($skewed['raw'], $skewed['signature']);
    assert_problem_response($gw->processWebHook(), 401, 'invalid_webhook_signature', 'Unauthorized');

    // 400 on valid signature over invalid JSON / JSON list / non-object data
    $badJson = 'not-json';
    $sigBadJson = 't=1700000000,v1=' . hash_hmac('sha256', "1700000000.{$badJson}", 'whsec_test_secret');
    set_webhook_request($badJson, $sigBadJson);
    assert_problem_response($gw->processWebHook(), 400, 'invalid_webhook_payload', 'Bad Request', ['not valid JSON']);

    $listJson = '["not","an","object"]';
    $sigList = 't=1700000000,v1=' . hash_hmac('sha256', "1700000000.{$listJson}", 'whsec_test_secret');
    set_webhook_request($listJson, $sigList);
    assert_problem_response($gw->processWebHook(), 400, 'invalid_webhook_payload', 'Bad Request', ['event_id must be']);

    $listData = sign_webhook([
        'event_id' => 'evt_list_data',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['a', 'b'],
    ]);
    set_webhook_request($listData['raw'], $listData['signature']);
    assert_problem_response($gw->processWebHook(), 400, 'invalid_webhook_payload', 'Bad Request');

    // 400 when invoice webhook only sends non-canonical data.id / top-level external_order_id
    $legacyOnly = sign_webhook([
        'event_id' => 'evt_legacy_fields',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['id' => 'inv_old', 'external_order_id' => 'tx_old', 'status' => 'paid'],
    ]);
    set_webhook_request($legacyOnly['raw'], $legacyOnly['signature']);
    assert_problem_response($gw->processWebHook(), 400, 'invalid_webhook_payload', 'Bad Request');

    // 500 when webhook secret is not configured
    $gwNoSecret = make_gateway(webhookSecret: '');
    set_webhook_request('{}', 't=1700000000,v1=abc');
    assert_problem_response($gwNoSecret->processWebHook(), 500, 'webhook_not_configured', 'Internal Server Error');
}

function test_m4_purchase_never_sends_email_as_client_id(): void
{
    reset_env();
    $order = new Order();
    $order->id = 88;
    $order->reference = 'ORD-88';
    $order->email = 'private-buyer@example.com';
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';
    $order->totalPrice = 10.00;

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_m4';
    $tx->paymentAmount = '10.00';
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);

    $transport = new MockTransport([
        json_response(201, ['invoice_id' => 'inv_m4', 'status' => 'awaiting_client', 'payment_url' => 'https://checkout.paymos.io/i/inv_m4']),
    ]);
    $res = make_gateway($transport)->purchase($tx, new OffsitePaymentForm());
    assert_true($res->isRedirect());
    $sent = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq('ORD-88', $sent['client_id']);
    assert_true(!str_contains((string) $transport->requests()[0]['body'], 'private-buyer@example.com'));

    // Markup/NUL sanitization and UTF-16 <= 200 limit
    $sanitized = PaymosMapper::sanitizeClientId("<b>ref\x00123</b>");
    assert_eq('ref123', $sanitized);
    $astral = PaymosMapper::sanitizeClientId(str_repeat("\u{1F680}", 120));
    assert_true($astral !== null && strlen($astral) === 400, '100 astral chars = 200 UTF-16 units = 400 UTF-8 bytes');
}

function test_l1_l2_capabilities_templates_plugin_and_manifest(): void
{
    reset_env();
    $gw = make_gateway();
    assert_true(!$gw->supportsPartialPayment(), 'supportsPartialPayment must be false');
    assert_true(!$gw->cpPaymentsEnabled(), 'cpPaymentsEnabled must be false');
    assert_true(!$gw->supportsPartialRefund(), 'supportsPartialRefund must be false');

    // Plugin::init registers Gateway::class on Gateways::EVENT_REGISTER_GATEWAY_TYPES
    $plugin = new Plugin();
    $plugin->init();
    $evt = new RegisterComponentTypesEvent();
    Event::trigger(Gateways::class, Gateways::EVENT_REGISTER_GATEWAY_TYPES, $evt);
    assert_true(in_array(Gateway::class, $evt->types, true), 'Plugin must register Gateway::class');

    // Template checks (L1, L2, H5, C5)
    $root = dirname(__DIR__);
    $twig = (string) file_get_contents($root . '/src/templates/gatewaySettings.twig');
    assert_true(!str_contains($twig, 'webhookUrl'), 'Duplicate Webhook URL field must be removed');
    assert_true(!str_contains($twig, 'apiBaseUrl'), 'Arbitrary apiBaseUrl field must be removed');
    assert_true(str_contains($twig, 'gateway.getApiKey(false)'));
    assert_true(str_contains($twig, 'gateway.getApiSecret(false)'));
    assert_true(str_contains($twig, 'gateway.getProjectId(false)'));
    assert_true(str_contains($twig, 'gateway.getWebhookSecret(false)'));
    assert_true(str_contains($twig, 'gateway.getDefaultNetwork(false)'));
    assert_true(str_contains($twig, 'prj_...'));
    assert_true(!str_contains($twig, 'UUID'));

    // Manifest, CHANGELOG 1.1.0, SVG icon, LICENSE
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    assert_eq('paymos/craft-commerce', $composer['name']);
    assert_eq('craft-plugin', $composer['type']);
    assert_eq('MIT', $composer['license']);
    assert_eq('https://paymos.io', $composer['homepage']);
    assert_eq('https://paymos.io', $composer['extra']['developerUrl']);
    assert_eq('https://paymos.io/docs/overview', $composer['extra']['documentationUrl']);
    assert_eq('paymos-commerce', $composer['extra']['handle']);
    assert_eq('Paymos\\CraftCommerce\\Plugin', $composer['extra']['class']);

    $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
    assert_true(str_contains($changelog, '## 1.1.1 - 2026-12-09'));
    assert_true(str_contains($changelog, '## 1.1.0 - 2026-12-08'));
    $svg = (string) file_get_contents($root . '/src/icon.svg');
    assert_true(str_contains($svg, '<svg') && str_contains($svg, 'viewBox='));
    assert_true(is_file($root . '/LICENSE.md'));

    // PaymosResponse states including failure() alias
    $fail = PaymosResponse::failure('Safe msg', 'inv_1', [], 'err_code');
    assert_true(!$fail->isSuccessful() && !$fail->isProcessing() && !$fail->isRedirect());
    assert_eq('err_code', $fail->getCode());
}

// ── Re-Audit Regression Tests (HIGH-1, HIGH-2, HIGH-3, MEDIUM-1, LOW-1) ──────

function test_reaudit_high1_overpayment_refund_and_cross_withdrawal_no_misbinding(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 501;
    $order->totalPrice = 100.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $purchaseTx = new Transaction();
    $purchaseTx->gatewayId = 7;
    $purchaseTx->hash = 'tx_overpay_100';
    $purchaseTx->reference = 'inv_overpay_100';
    $purchaseTx->type = TransactionRecord::TYPE_PURCHASE;
    $purchaseTx->status = TransactionRecord::STATUS_SUCCESS;
    $purchaseTx->amount = 100.00;
    $purchaseTx->paymentAmount = 100.00;
    $purchaseTx->currency = 'USD';
    $purchaseTx->paymentCurrency = 'USD';
    $purchaseTx->setOrder($order);
    $txService->add($purchaseTx);

    // An in-flight full refund already bound to wdr_full_1
    $inFlightFull = $txService->createTransaction(null, $purchaseTx, TransactionRecord::TYPE_REFUND);
    $inFlightFull->status = TransactionRecord::STATUS_PROCESSING;
    $inFlightFull->reference = 'wdr_full_1';
    $txService->add($inFlightFull);

    $liveInvoice = [
        'invoice_id' => 'inv_overpay_100',
        'project_id' => 'prj_craft_1',
        'status' => 'paid_over',
        'is_test' => true,
        'order' => ['external_id' => 'tx_overpay_100', 'amount' => '100.00', 'currency' => 'USD'],
    ];

    // (a) Overpayment refund webhook on same invoice -> ignored cleanly, never misbinds wdr_full_1, order stays paid!
    $overpaymentRefund = [
        'withdrawal_id' => 'wdr_overpay_1',
        'invoice_id' => 'inv_overpay_100',
        'mode' => 'overpayment',
        'external_order_id' => 'dash-overpay-1',
        'status' => 'completed',
        'is_test' => true,
        'amount' => '5.00',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'destination_address' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'type' => 'refund',
        'project_id' => 'prj_craft_1',
    ];
    $gw1 = make_gateway(new MockTransport([
        json_response(200, $overpaymentRefund),
        json_response(200, $liveInvoice),
    ]));
    $signedOverpay = sign_webhook([
        'event_id' => 'evt_overpay_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $overpaymentRefund,
    ]);
    set_webhook_request($signedOverpay['raw'], $signedOverpay['signature']);
    $resOverpay = $gw1->processWebHook();
    assert_eq(200, $resOverpay->statusCode);
    assert_eq('ignored_overpayment_refund', $resOverpay->data['outcome']);
    assert_eq(100.0, $txService->refundableAmountForTransaction($purchaseTx), 'Overpayment refund must NOT mark Craft order refunded');
    assert_eq(1, count($txService->getChildrenByTransactionId((int) $purchaseTx->id)), 'No new Craft TYPE_REFUND child may be created');

    // (b) A different full-mode withdrawal_id (wdr_full_other) must NEVER misbind onto bound child wdr_full_1!
    $otherFullRefund = array_merge($overpaymentRefund, [
        'withdrawal_id' => 'wdr_full_other',
        'mode' => 'full',
        'external_order_id' => 'craft_refund_tx_overpay_100',
        'amount' => '100.00',
    ]);
    $transportOther = new MockTransport([]);
    $gw2 = make_gateway($transportOther);
    $signedOther = sign_webhook([
        'event_id' => 'evt_cross_wdr_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000005,
        'data' => $otherFullRefund,
    ]);
    set_webhook_request($signedOther['raw'], $signedOther['signature']);
    $resOther = $gw2->processWebHook();
    assert_problem_response($resOther, 409, 'transaction_not_found', 'Conflict');
    assert_eq(0, count($transportOther->requests()));
    assert_eq(100.0, $txService->refundableAmountForTransaction($purchaseTx));
    assert_true(!(new CraftEventStore())->isCommitted('evt_cross_wdr_1'));

    // (c) Even if an unbound (reference='') STATUS_PROCESSING child exists, an overpayment refund
    // is STILL ignored after VerifiedRefund::fromApi() sees mode !== 'full'!
    $unbound = $txService->createTransaction(null, $purchaseTx, TransactionRecord::TYPE_REFUND);
    $unbound->status = TransactionRecord::STATUS_PROCESSING;
    $unbound->reference = '';
    $txService->add($unbound);

    $overpayWithUnbound = array_merge($overpaymentRefund, ['withdrawal_id' => 'wdr_overpay_2']);
    $gw3 = make_gateway(new MockTransport([
        json_response(200, $overpayWithUnbound),
        json_response(200, $liveInvoice),
    ]));
    $signedOverpay2 = sign_webhook([
        'event_id' => 'evt_overpay_2',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000010,
        'data' => $overpayWithUnbound,
    ]);
    set_webhook_request($signedOverpay2['raw'], $signedOverpay2['signature']);
    $resOverpay2 = $gw3->processWebHook();
    assert_eq(200, $resOverpay2->statusCode);
    assert_eq('ignored_overpayment_refund', $resOverpay2->data['outcome']);
    assert_eq(100.0, $txService->refundableAmountForTransaction($purchaseTx));
}

function test_reaudit_high2_refund_retry_key_after_timeout_vs_confirmed_cancelled(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 502;
    $order->totalPrice = 45.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $parent = new Transaction();
    $parent->gatewayId = 7;
    $parent->hash = 'parent_retry_hash';
    $parent->reference = 'inv_retry_45';
    $parent->type = TransactionRecord::TYPE_PURCHASE;
    $parent->status = TransactionRecord::STATUS_SUCCESS;
    $parent->amount = 45.00;
    $parent->paymentAmount = 45.00;
    $parent->currency = 'USD';
    $parent->paymentCurrency = 'USD';
    $parent->setOrder($order);
    $txService->add($parent);

    // (a) Simulate a prior network-timeout failure child (reference = invoiceId, code = gateway_error):
    // NOT a confirmed failed withdrawal -> retry MUST reuse craft_refund_{parentHash}!
    $timeoutChild = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $timeoutChild->status = TransactionRecord::STATUS_FAILED;
    $timeoutChild->reference = 'inv_retry_45';
    $timeoutChild->code = 'gateway_error';
    $txService->add($timeoutChild);

    $paidInvoice45 = [
        'invoice_id' => 'inv_retry_45',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'parent_retry_hash', 'amount' => '45.00', 'currency' => 'USD'],
    ];

    $attempt0 = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $attempt0->hash = 'child_attempt_0';
    $transport0 = new MockTransport([
        json_response(200, $paidInvoice45),
        json_response(201, ['withdrawal_id' => 'wdr_try_0', 'invoice_id' => 'inv_retry_45', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => true]),
    ]);
    $gw0 = make_gateway($transport0);
    $res0 = $gw0->refund($attempt0);
    assert_true($res0->isProcessing());
    $body0 = json_decode($transport0->requests()[1]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq('craft_refund_parent_retry_hash', $body0['external_order_id']);

    // Save the processing child + confirmed withdrawal.cancelled child for wdr_try_0
    $attempt0->status = TransactionRecord::STATUS_PROCESSING;
    $attempt0->reference = 'wdr_try_0';
    $txService->add($attempt0);
    $cancelledChild = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $cancelledChild->status = TransactionRecord::STATUS_FAILED;
    $cancelledChild->reference = 'wdr_try_0';
    $cancelledChild->code = 'withdrawal.cancelled';
    $txService->add($cancelledChild);

    // (b) Retry after confirmed withdrawal.cancelled MUST send craft_refund_{parentHash}_r1 and succeed!
    assert_true($gw0->transactionSupportsRefund($parent));
    $attempt1 = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
    $attempt1->hash = 'child_attempt_1';
    $transport1 = new MockTransport([
        json_response(200, $paidInvoice45),
        json_response(201, ['withdrawal_id' => 'wdr_try_1', 'invoice_id' => 'inv_retry_45', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => true]),
    ]);
    $gw1 = make_gateway($transport1);
    $res1 = $gw1->refund($attempt1);
    assert_true($res1->isProcessing());
    assert_eq('wdr_try_1', $res1->getTransactionReference());
    $body1 = json_decode($transport1->requests()[1]['body'], true, 512, JSON_THROW_ON_ERROR);
    assert_eq('craft_refund_parent_retry_hash_r1', $body1['external_order_id']);

    // (c) parseParentHashFromRefundExternalOrderId & getTransactionHashFromWebhook strip _r{n} cleanly
    assert_eq('parent_retry_hash', PaymosMapper::parseParentHashFromRefundExternalOrderId('craft_refund_parent_retry_hash'));
    assert_eq('parent_retry_hash', PaymosMapper::parseParentHashFromRefundExternalOrderId('craft_refund_parent_retry_hash_r1'));
    assert_eq('parent_retry_hash', PaymosMapper::parseParentHashFromRefundExternalOrderId('craft_refund_parent_retry_hash_r12'));
    Craft::$app->request = new Request(json_encode([
        'event_type' => 'withdrawal.completed',
        'data' => ['type' => 'refund', 'withdrawal_id' => 'wdr_try_1', 'external_order_id' => 'craft_refund_parent_retry_hash_r1'],
    ], JSON_THROW_ON_ERROR));
    assert_eq('parent_retry_hash', $gw1->getTransactionHashFromWebhook());

    // (d) Long hash stays <= 200 UTF-16 code units with _r12 suffix preserved
    $longKey = PaymosMapper::buildRefundExternalOrderId(str_repeat('a', 250), 12);
    assert_eq(200, strlen($longKey));
    assert_true(str_ends_with($longKey, '_r12'));
}

function test_reaudit_high3_broken_server_credentials_during_webhook_returns_500_not_400(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 503;
    $order->totalPrice = 25.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_cfg_500';
    $tx->reference = 'inv_cfg_500';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 25.00;
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);

    // Validly signed webhook, but server has broken/missing API key -> MUST return 500 + Craft::error, NOT 400!
    $gwBroken = make_gateway();
    $gwBroken->setApiKey('');

    $signed = sign_webhook([
        'event_id' => 'evt_cfg_500',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_cfg_500',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'tx_cfg_500', 'amount' => '25.00', 'currency' => 'USD'],
        ],
    ]);
    set_webhook_request($signed['raw'], $signed['signature']);
    $res = $gwBroken->processWebHook();
    assert_problem_response($res, 500, 'internal_error', 'Internal Server Error', ['apiKey', 'pk_', 'sk_', 'non-empty string']);
    assert_true(has_log('error', 'Unexpected error processing Paymos webhook'));
    assert_true(!(new CraftEventStore())->isCommitted('evt_cfg_500'), 'Failed 500 delivery must NOT commit event_id');
}

function test_reaudit_medium1_unset_env_var_webhook_secret_and_default_network_fail_validate(): void
{
    reset_env();
    // Neither UNSET_WEBHOOK_SECRET nor UNSET_DEFAULT_NETWORK exists in App::$env
    $gw1 = make_gateway();
    $gw1->setWebhookSecret('$UNSET_WEBHOOK_SECRET');
    assert_true(!$gw1->validate(), 'Unresolved $UNSET_WEBHOOK_SECRET must fail validate() even with Yii2 skipOnEmpty default');
    assert_true($gw1->getErrors('webhookSecret') !== []);

    $gw2 = make_gateway();
    $gw2->setDefaultNetwork('$UNSET_DEFAULT_NETWORK');
    assert_true(!$gw2->validate(), 'Unresolved $UNSET_DEFAULT_NETWORK must fail validate()');
    assert_true($gw2->getErrors('defaultNetwork') !== []);

    // Explicitly empty optional fields still pass validate()
    $gw3 = make_gateway(webhookSecret: '', defaultNetwork: null);
    assert_true($gw3->validate(), 'Empty optional webhookSecret and defaultNetwork must pass validate()');
}

function test_reaudit_low1_partial_credit_settles_and_negative_outstanding_balance_handled_cleanly(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();

    // (a) Order total is $100, prior $40 gift-voucher/store-credit applied -> outstandingBalance = $60.00!
    // Paymos invoice & tx are $60.00 USD -> MUST settle cleanly in both completePurchase() and processWebHook()!
    $creditOrder = new Order();
    $creditOrder->id = 504;
    $creditOrder->currency = 'USD';
    $creditOrder->paymentCurrency = 'USD';
    $creditOrder->totalPrice = 100.00;
    $creditOrder->outstandingBalance = 60.00;

    $creditTx = new Transaction();
    $creditTx->gatewayId = 7;
    $creditTx->hash = 'tx_partial_credit_60';
    $creditTx->reference = 'inv_partial_credit_60';
    $creditTx->status = TransactionRecord::STATUS_REDIRECT;
    $creditTx->amount = 60.00;
    $creditTx->paymentAmount = 60.00;
    $creditTx->currency = 'USD';
    $creditTx->paymentCurrency = 'USD';
    $creditTx->setOrder($creditOrder);
    $txService->add($creditTx);

    $paid60 = [
        'invoice_id' => 'inv_partial_credit_60',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_partial_credit_60', 'amount' => '60.00', 'currency' => 'USD'],
    ];
    $gwCredit = make_gateway(new MockTransport([
        json_response(200, $paid60),
        json_response(200, $paid60),
    ]));

    $cpRes = $gwCredit->completePurchase($creditTx);
    assert_true($cpRes->isSuccessful(), 'Order with prior store credit matching outstandingBalance must settle');

    $signed60 = sign_webhook([
        'event_id' => 'evt_partial_credit_60',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $paid60,
    ]);
    set_webhook_request($signed60['raw'], $signed60['signature']);
    $whRes = $gwCredit->processWebHook();
    assert_eq(200, $whRes->statusCode);
    assert_eq('success', $whRes->data['outcome']);
    assert_true($txService->isTransactionSuccessful($creditTx));

    // (b) Negative outstandingBalance (-5.00) -> clean AmountGuard mismatch (NOT uncaught exception / 500)!
    $negOrder = new Order();
    $negOrder->id = 505;
    $negOrder->currency = 'USD';
    $negOrder->paymentCurrency = 'USD';
    $negOrder->totalPrice = 100.00;
    $negOrder->outstandingBalance = -5.00;

    $negTx = new Transaction();
    $negTx->gatewayId = 7;
    $negTx->hash = 'tx_neg_bal';
    $negTx->reference = 'inv_neg_bal';
    $negTx->status = TransactionRecord::STATUS_REDIRECT;
    $negTx->paymentAmount = 50.00;
    $negTx->paymentCurrency = 'USD';
    $negTx->setOrder($negOrder);
    $txService->add($negTx);

    $paid50 = [
        'invoice_id' => 'inv_neg_bal',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_neg_bal', 'amount' => '50.00', 'currency' => 'USD'],
    ];
    $gwNeg = make_gateway(new MockTransport([
        json_response(200, $paid50),
        json_response(200, $paid50),
    ]));

    Craft::resetLogs();
    $negCp = $gwNeg->completePurchase($negTx);
    assert_true(!$negCp->isSuccessful());
    assert_eq('amount_mismatch', $negCp->getCode(), 'Negative outstandingBalance must produce amount_mismatch, not gateway_error');
    assert_true(has_log('error', 'Manual review required'));

    Craft::resetLogs();
    $signedNeg = sign_webhook([
        'event_id' => 'evt_neg_bal',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $paid50,
    ]);
    set_webhook_request($signedNeg['raw'], $signedNeg['signature']);
    $negWh = $gwNeg->processWebHook();
    assert_eq(200, $negWh->statusCode);
    assert_eq('amount_mismatch_manual_review', $negWh->data['status']);
    assert_true(!$txService->isTransactionSuccessful($negTx));
    assert_true(has_log('error', 'Manual review required'));
}

// ── RFC 9457 ProblemDetails & Zero Exception Leakage (1.1.1) ──────────────────

function test_rfc9457_refund_and_invoice_webhook_errors_return_canonical_problem_details(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 601;
    $order->totalPrice = 80.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $purchaseTx = new Transaction();
    $purchaseTx->gatewayId = 7;
    $purchaseTx->hash = 'tx_pd_80';
    $purchaseTx->reference = 'inv_pd_80';
    $purchaseTx->type = TransactionRecord::TYPE_PURCHASE;
    $purchaseTx->status = TransactionRecord::STATUS_SUCCESS;
    $purchaseTx->amount = 80.00;
    $purchaseTx->paymentAmount = 80.00;
    $purchaseTx->currency = 'USD';
    $purchaseTx->paymentCurrency = 'USD';
    $purchaseTx->setOrder($order);
    $txService->add($purchaseTx);

    $refundTx = $txService->createTransaction(null, $purchaseTx, TransactionRecord::TYPE_REFUND);
    $refundTx->status = TransactionRecord::STATUS_PROCESSING;
    $refundTx->reference = 'wdr_pd_80';
    $txService->add($refundTx);

    $gw = make_gateway();

    // 1. Missing withdrawal_id -> 400 invalid_webhook_payload
    $signedMissingWdr = sign_webhook([
        'event_id' => 'evt_pd_missing_wdr',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['type' => 'refund', 'status' => 'completed'],
    ]);
    set_webhook_request($signedMissingWdr['raw'], $signedMissingWdr['signature']);
    assert_problem_response($gw->processWebHook(), 400, 'invalid_webhook_payload', 'Bad Request');

    // 2. Foreign refund transaction -> 403 gateway_mismatch
    $foreignRefund = new Transaction();
    $foreignRefund->gatewayId = 999;
    $foreignRefund->type = TransactionRecord::TYPE_REFUND;
    $foreignRefund->status = TransactionRecord::STATUS_PROCESSING;
    $foreignRefund->reference = 'wdr_foreign_999';
    $txService->add($foreignRefund);

    $signedForeignWdr = sign_webhook([
        'event_id' => 'evt_pd_foreign_wdr',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['type' => 'refund', 'withdrawal_id' => 'wdr_foreign_999', 'status' => 'completed'],
    ]);
    set_webhook_request($signedForeignWdr['raw'], $signedForeignWdr['signature']);
    assert_problem_response($gw->processWebHook(), 403, 'gateway_mismatch', 'Forbidden');

    // 3. Refund with foreign parent purchase transaction -> 403 gateway_mismatch
    $foreignParent = new Transaction();
    $foreignParent->gatewayId = 999;
    $foreignParent->type = TransactionRecord::TYPE_PURCHASE;
    $foreignParent->status = TransactionRecord::STATUS_SUCCESS;
    $foreignParent->reference = 'inv_foreign_parent';
    $txService->add($foreignParent);

    $orphanRefund = $txService->createTransaction(null, $foreignParent, TransactionRecord::TYPE_REFUND);
    $orphanRefund->gatewayId = 7;
    $orphanRefund->status = TransactionRecord::STATUS_PROCESSING;
    $orphanRefund->reference = 'wdr_orphan_parent';
    $txService->add($orphanRefund);

    $signedOrphan = sign_webhook([
        'event_id' => 'evt_pd_orphan_parent',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['type' => 'refund', 'withdrawal_id' => 'wdr_orphan_parent', 'status' => 'completed'],
    ]);
    set_webhook_request($signedOrphan['raw'], $signedOrphan['signature']);
    assert_problem_response($gw->processWebHook(), 403, 'gateway_mismatch', 'Forbidden');

    // 4. Live refund missing invoice_id -> 409 missing_invoice_id
    $gwMissingInv = make_gateway(new MockTransport([
        json_response(200, ['withdrawal_id' => 'wdr_pd_80', 'status' => 'completed', 'type' => 'refund']),
    ]));
    $signedNoInv = sign_webhook([
        'event_id' => 'evt_pd_no_inv',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['type' => 'refund', 'withdrawal_id' => 'wdr_pd_80', 'status' => 'completed'],
    ]);
    set_webhook_request($signedNoInv['raw'], $signedNoInv['signature']);
    assert_problem_response($gwMissingInv->processWebHook(), 409, 'missing_invoice_id', 'Conflict');

    // 5. Invalid VerifiedRefund evidence -> 409 refund_evidence_invalid with ZERO exception message leakage
    $badEvidenceRefund = [
        'withdrawal_id' => 'wdr_pd_80',
        'invoice_id' => 'inv_pd_80',
        'mode' => 'full',
        'status' => 'completed',
        'is_test' => true,
        'type' => 'refund',
        'project_id' => 'prj_craft_1',
        // Missing required destination_address/amount/currency -> VerifiedRefund::fromApi throws UnexpectedValueException
    ];
    $liveInvoice = [
        'invoice_id' => 'inv_pd_80',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_pd_80', 'amount' => '80.00', 'currency' => 'USD'],
    ];
    $gwBadEvidence = make_gateway(new MockTransport([
        json_response(200, $badEvidenceRefund),
        json_response(200, $liveInvoice),
    ]));
    $signedBadEv = sign_webhook([
        'event_id' => 'evt_pd_bad_ev',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $badEvidenceRefund,
    ]);
    set_webhook_request($signedBadEv['raw'], $signedBadEv['signature']);
    assert_problem_response($gwBadEvidence->processWebHook(), 409, 'refund_evidence_invalid', 'Conflict', ['UnexpectedValueException', 'destination_address']);

    // 6. Refund binding mismatch (wrong project_id) -> 409 refund_binding_mismatch
    $validRefundBase = [
        'withdrawal_id' => 'wdr_pd_80',
        'invoice_id' => 'inv_pd_80',
        'mode' => 'full',
        'external_order_id' => 'craft_refund_tx_pd_80',
        'status' => 'completed',
        'is_test' => true,
        'amount' => '80.00',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'destination_address' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'type' => 'refund',
        'project_id' => 'prj_WRONG',
    ];
    $gwWrongProj = make_gateway(new MockTransport([
        json_response(200, $validRefundBase),
        json_response(200, array_merge($liveInvoice, ['project_id' => 'prj_WRONG'])),
    ]));
    $signedWrongProj = sign_webhook([
        'event_id' => 'evt_pd_wrong_proj',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $validRefundBase,
    ]);
    set_webhook_request($signedWrongProj['raw'], $signedWrongProj['signature']);
    assert_problem_response($gwWrongProj->processWebHook(), 409, 'refund_binding_mismatch', 'Conflict', ['prj_WRONG']);

    // 7. Refund status mismatch (webhook says completed, live API says signed) -> 409 status_mismatch
    $signedRefundLive = array_merge($validRefundBase, ['project_id' => 'prj_craft_1', 'status' => 'signed']);
    $gwStatusMismatch = make_gateway(new MockTransport([
        json_response(200, $signedRefundLive),
        json_response(200, $liveInvoice),
    ]));
    $signedStatusMismatch = sign_webhook([
        'event_id' => 'evt_pd_status_mismatch',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => array_merge($signedRefundLive, ['status' => 'completed']),
    ]);
    set_webhook_request($signedStatusMismatch['raw'], $signedStatusMismatch['signature']);
    assert_problem_response($gwStatusMismatch->processWebHook(), 409, 'status_mismatch', 'Conflict');

    // 8. Refund saveTransaction failure -> 500 transaction_persistence_failed
    $completedRefundLive = array_merge($validRefundBase, ['project_id' => 'prj_craft_1', 'status' => 'completed']);
    $txService->failNextSave = true;
    $gwSaveFail = make_gateway(new MockTransport([
        json_response(200, $completedRefundLive),
        json_response(200, $liveInvoice),
    ]));
    $signedSaveFail = sign_webhook([
        'event_id' => 'evt_pd_ref_save_fail',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $completedRefundLive,
    ]);
    set_webhook_request($signedSaveFail['raw'], $signedSaveFail['signature']);
    assert_problem_response($gwSaveFail->processWebHook(), 500, 'transaction_persistence_failed', 'Internal Server Error');

    // 9. Invoice expired saveTransaction failure -> 500 transaction_persistence_failed
    $openTx = new Transaction();
    $openTx->gatewayId = 7;
    $openTx->hash = 'tx_pd_exp';
    $openTx->reference = 'inv_pd_exp';
    $openTx->status = TransactionRecord::STATUS_REDIRECT;
    $openTx->paymentAmount = 80.00;
    $openTx->paymentCurrency = 'USD';
    $openTx->setOrder($order);
    $txService->add($openTx);

    $expiredInv = [
        'invoice_id' => 'inv_pd_exp',
        'project_id' => 'prj_craft_1',
        'status' => 'expired',
        'is_test' => true,
        'order' => ['external_id' => 'tx_pd_exp', 'amount' => '80.00', 'currency' => 'USD'],
    ];
    $txService->failNextSave = true;
    $gwExpFail = make_gateway(new MockTransport([json_response(200, $expiredInv)]));
    $signedExpFail = sign_webhook([
        'event_id' => 'evt_pd_exp_save_fail',
        'event_type' => 'invoice.expired',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $expiredInv,
    ]);
    set_webhook_request($signedExpFail['raw'], $signedExpFail['signature']);
    assert_problem_response($gwExpFail->processWebHook(), 500, 'transaction_persistence_failed', 'Internal Server Error');
}

function test_rfc9457_zero_exception_leakage_and_secret_redaction_in_logs(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 602;
    $order->totalPrice = 30.00;
    $order->currency = 'USD';
    $order->paymentCurrency = 'USD';

    $tx = new Transaction();
    $tx->gatewayId = 7;
    $tx->hash = 'tx_leak_test';
    $tx->reference = 'inv_leak_test';
    $tx->status = TransactionRecord::STATUS_REDIRECT;
    $tx->paymentAmount = 30.00;
    $tx->paymentCurrency = 'USD';
    $tx->setOrder($order);
    $txService->add($tx);

    // Transport throws RuntimeException whose message starts with "Webhook " AND contains secrets + CRLF.
    // Must return 500 internal_error (NOT 400!), never leak message over HTTP, and redact secrets in Craft::error logs.
    $secretCrashTransport = new class implements TransportInterface {
        public function request($method, $url, array $headers, $body, $timeoutSeconds)
        {
            throw new \RuntimeException(
                "Webhook upstream crash 10.9.8.7 using sk_test_secret and whsec_test_secret and sk_live_other999\r\nAuthorization: HMAC-SHA256 pk_live_abc:sig999"
            );
        }
    };

    $gw = make_gateway($secretCrashTransport);
    $signed = sign_webhook([
        'event_id' => 'evt_leak_crash_1',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_leak_test',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'tx_leak_test', 'amount' => '30.00', 'currency' => 'USD'],
        ],
    ]);
    Craft::resetLogs();
    set_webhook_request($signed['raw'], $signed['signature']);
    $res = $gw->processWebHook();
    assert_problem_response($res, 500, 'internal_error', 'Internal Server Error', [
        '10.9.8.7',
        'sk_test_secret',
        'whsec_test_secret',
        'sk_live_other999',
        'sig999',
        'upstream crash',
    ]);

    // Verify server-side Craft::error log redacted every secret and stripped CRLF
    assert_true(has_log('error', '[REDACTED]'), 'Expected redacted secret marker in webhook error log');
    assert_true(!has_log('error', 'sk_test_secret'), 'Configured API secret must be redacted from logs');
    assert_true(!has_log('error', 'whsec_test_secret'), 'Configured webhook secret must be redacted from logs');
    assert_true(!has_log('error', 'sk_live_other999'), 'sk_live_* secret prefix must be redacted from logs');
    assert_true(!has_log('error', 'sig999'), 'HMAC-SHA256 Authorization token must be redacted from logs');
    foreach (Craft::$logs as $entry) {
        assert_true(!str_contains($entry['message'], "\r") && !str_contains($entry['message'], "\n"), 'Log entries must strip CR/LF control characters');
    }

    // Verify purchase(), completePurchase(), and refund() also never leak exceptions and redact secrets in logs
    Craft::resetLogs();
    $pRes = $gw->purchase($tx, new OffsitePaymentForm());
    $cRes = $gw->completePurchase($tx);
    $rRes = $gw->refund($tx);
    foreach ([$pRes, $cRes, $rRes] as $resp) {
        assert_true(!$resp->isSuccessful() && !$resp->isRedirect() && !$resp->isProcessing());
        foreach (['10.9.8.7', 'sk_test_secret', 'whsec_test_secret', 'sk_live_other999', 'sig999', 'upstream crash'] as $secret) {
            assert_true(!str_contains($resp->getMessage(), $secret), "Gateway response leaked {$secret}");
        }
    }
    assert_true(has_log('error', '[REDACTED]'), 'Expected redacted secret marker in gateway logs');
    assert_true(!has_log('error', 'sk_test_secret'));
    assert_true(!has_log('error', 'whsec_test_secret'));
    assert_true(!has_log('error', 'sk_live_other999'));
    assert_true(!has_log('error', 'sig999'));
}

// ── R9-A6-04 & R9-A6-05 Regressions ──────────────────────────────────────────

function test_r9_a6_04_foreign_refund_returns_200_zero_api_calls_and_preserves_craft_race_409(): void
{
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();

    // Seed a purchase transaction owned by a DIFFERENT gateway (gatewayId = 999)
    $otherGatewayOrder = new Order();
    $otherGatewayOrder->id = 701;
    $otherGatewayOrder->totalPrice = 40.00;
    $otherGatewayPurchase = new Transaction();
    $otherGatewayPurchase->gatewayId = 999;
    $otherGatewayPurchase->hash = 'tx_other_gw_701';
    $otherGatewayPurchase->reference = 'inv_other_gw_701';
    $otherGatewayPurchase->type = TransactionRecord::TYPE_PURCHASE;
    $otherGatewayPurchase->status = TransactionRecord::STATUS_SUCCESS;
    $otherGatewayPurchase->paymentAmount = 40.00;
    $otherGatewayPurchase->paymentCurrency = 'USD';
    $otherGatewayPurchase->setOrder($otherGatewayOrder);
    $txService->add($otherGatewayPurchase);

    $transport = new MockTransport([]);
    $gw = make_gateway($transport, id: 7);

    // (a) Foreign mode=full refund from another store sharing the Paymos project -> 200 ignored_foreign_refund, 0 API calls, dedup committed
    $foreignFull = [
        'event_id' => 'evt_r9_foreign_full_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'withdrawal_id' => 'wdr_foreign_full_1',
            'invoice_id' => 'inv_other_woo_1',
            'mode' => 'full',
            'external_order_id' => 'woo_refund_999',
            'status' => 'completed',
            'type' => 'refund',
            'is_test' => true,
        ],
    ];
    $signedFull = sign_webhook($foreignFull);
    set_webhook_request($signedFull['raw'], $signedFull['signature']);
    $resFull = $gw->processWebHook();
    assert_eq(200, $resFull->statusCode, 'R9-A6-04: foreign full refund must return HTTP 200');
    assert_eq('ignored_foreign_refund', $resFull->data['outcome']);
    assert_eq(0, count($transport->requests()), 'R9-A6-04: foreign full refund must make 0 API calls');
    assert_true((new CraftEventStore())->isCommitted('evt_r9_foreign_full_1'));

    // Redelivery is deduplicated cleanly with 0 API calls
    set_webhook_request($signedFull['raw'], $signedFull['signature']);
    $resFullDup = $gw->processWebHook();
    assert_eq(200, $resFullDup->statusCode);
    assert_true($resFullDup->data['duplicate'] === true);
    assert_eq(0, count($transport->requests()));

    // (b) Foreign mode=overpayment refund -> 200 ignored_foreign_refund with 0 API calls (not 2 wasted GET calls!)
    $foreignOverpay = [
        'event_id' => 'evt_r9_foreign_overpay_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000005,
        'data' => [
            'withdrawal_id' => 'wdr_foreign_overpay_1',
            'invoice_id' => 'inv_other_woo_2',
            'mode' => 'overpayment',
            'external_order_id' => 'dash_overpay_other_2',
            'status' => 'completed',
            'type' => 'refund',
            'is_test' => true,
        ],
    ];
    $signedOverpay = sign_webhook($foreignOverpay);
    set_webhook_request($signedOverpay['raw'], $signedOverpay['signature']);
    $resOverpay = $gw->processWebHook();
    assert_eq(200, $resOverpay->statusCode, 'R9-A6-04: foreign overpayment refund must return HTTP 200');
    assert_eq('ignored_foreign_refund', $resOverpay->data['outcome']);
    assert_eq(0, count($transport->requests()), 'R9-A6-04: foreign overpayment refund must make 0 API calls');
    assert_true((new CraftEventStore())->isCommitted('evt_r9_foreign_overpay_1'));

    // (c) Invoice belonging to another Craft gateway (gatewayId=999) with non-craft_refund_ key -> 200 ignored_foreign_refund, 0 API calls
    $otherGwRefund = [
        'event_id' => 'evt_r9_other_gw_ref_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000010,
        'data' => [
            'withdrawal_id' => 'wdr_other_gw_1',
            'invoice_id' => 'inv_other_gw_701',
            'mode' => 'full',
            'external_order_id' => 'external_other_gw_1',
            'status' => 'completed',
            'type' => 'refund',
            'is_test' => true,
        ],
    ];
    $signedOtherGw = sign_webhook($otherGwRefund);
    set_webhook_request($signedOtherGw['raw'], $signedOtherGw['signature']);
    $resOtherGw = $gw->processWebHook();
    assert_eq(200, $resOtherGw->statusCode);
    assert_eq('ignored_foreign_refund', $resOtherGw->data['outcome']);
    assert_eq(0, count($transport->requests()));
    assert_true((new CraftEventStore())->isCommitted('evt_r9_other_gw_ref_1'));

    // (d) Genuine Craft commit race via craft_refund_ external_order_id -> STILL returns retryable 409 without committing dedup!
    $craftRaceByKey = [
        'event_id' => 'evt_r9_craft_race_key',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000015,
        'data' => [
            'withdrawal_id' => 'wdr_craft_race_1',
            'invoice_id' => 'inv_craft_race_missing',
            'mode' => 'full',
            'external_order_id' => 'craft_refund_tx_race_parent',
            'status' => 'completed',
            'type' => 'refund',
            'is_test' => true,
        ],
    ];
    $signedRaceKey = sign_webhook($craftRaceByKey);
    set_webhook_request($signedRaceKey['raw'], $signedRaceKey['signature']);
    $resRaceKey = $gw->processWebHook();
    assert_problem_response($resRaceKey, 409, 'transaction_not_found', 'Conflict');
    assert_eq(0, count($transport->requests()));
    assert_true(!(new CraftEventStore())->isCommitted('evt_r9_craft_race_key'));

    // (e) Dashboard/API mode=full refund (non-craft_refund_ key) on locally owned invoice -> observed with HTTP 200 + dedup commit!
    $ownedOrder = new Order();
    $ownedOrder->id = 702;
    $ownedOrder->totalPrice = 55.00;
    $ownedPurchase = new Transaction();
    $ownedPurchase->gatewayId = 7;
    $ownedPurchase->hash = 'tx_owned_702';
    $ownedPurchase->reference = 'inv_owned_702';
    $ownedPurchase->type = TransactionRecord::TYPE_PURCHASE;
    $ownedPurchase->status = TransactionRecord::STATUS_SUCCESS;
    $ownedPurchase->paymentAmount = 55.00;
    $ownedPurchase->paymentCurrency = 'USD';
    $ownedPurchase->setOrder($ownedOrder);
    $txService->add($ownedPurchase);

    $dashFullRefund = [
        'withdrawal_id' => 'wdr_owned_dash_2',
        'invoice_id' => 'inv_owned_702',
        'mode' => 'full',
        'external_order_id' => 'dash_manual_full_702',
        'status' => 'completed',
        'type' => 'refund',
        'is_test' => true,
        'project_id' => 'prj_craft_1',
        'amount' => '55.00',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
        'destination_address' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
    ];
    $ownedLiveInv = [
        'invoice_id' => 'inv_owned_702',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => ['external_id' => 'tx_owned_702', 'amount' => '55.00', 'currency' => 'USD'],
    ];
    $gwDashFull = make_gateway(new MockTransport([
        json_response(200, $dashFullRefund),
        json_response(200, $ownedLiveInv),
    ]), id: 7);
    $craftDashEvent = [
        'event_id' => 'evt_r10_dash_full_local',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000020,
        'data' => $dashFullRefund,
    ];
    Craft::resetLogs();
    $signedDashFull = sign_webhook($craftDashEvent);
    set_webhook_request($signedDashFull['raw'], $signedDashFull['signature']);
    $resDashFull = $gwDashFull->processWebHook();
    assert_eq(200, $resDashFull->statusCode, 'R10-A4-03: Dashboard full refund must return HTTP 200');
    assert_eq('observed_external_refund', $resDashFull->data['outcome']);
    assert_true((new CraftEventStore())->isCommitted('evt_r10_dash_full_local'));
    assert_true(has_log('warning', 'Observed external Dashboard/API full Paymos refund'));
}

function test_r9_a6_05_invoice_webhook_guards_failed_transaction_failed_child_and_cancelled_order(): void
{
    foreach (['invoice.paid' => 'paid', 'invoice.paid_over' => 'paid_over'] as $eventType => $invoiceStatus) {
        // Case 1: Root purchase transaction itself is STATUS_FAILED
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $order1 = new Order();
        $order1->id = 801;
        $order1->totalPrice = 70.00;
        $order1->currency = 'USD';
        $order1->paymentCurrency = 'USD';

        $failedTx = new Transaction();
        $failedTx->gatewayId = 7;
        $failedTx->hash = 'tx_r9_failed_' . $invoiceStatus;
        $failedTx->reference = 'inv_r9_failed_' . $invoiceStatus;
        $failedTx->type = TransactionRecord::TYPE_PURCHASE;
        $failedTx->status = TransactionRecord::STATUS_FAILED;
        $failedTx->amount = 70.00;
        $failedTx->paymentAmount = 70.00;
        $failedTx->currency = 'USD';
        $failedTx->paymentCurrency = 'USD';
        $failedTx->setOrder($order1);
        $txService->add($failedTx);

        $liveInv1 = [
            'invoice_id' => $failedTx->reference,
            'project_id' => 'prj_craft_1',
            'status' => $invoiceStatus,
            'is_test' => true,
            'order' => ['external_id' => $failedTx->hash, 'amount' => '70.00', 'currency' => 'USD'],
        ];
        $gw1 = make_gateway(new MockTransport([json_response(200, $liveInv1)]));
        $evt1 = [
            'event_id' => 'evt_r9_failed_root_' . $invoiceStatus,
            'event_type' => $eventType,
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => $liveInv1,
        ];
        $signed1 = sign_webhook($evt1);
        set_webhook_request($signed1['raw'], $signed1['signature']);
        $res1 = $gw1->processWebHook();
        assert_eq(200, $res1->statusCode, "R9-A6-05 root failed ({$eventType}) must return 200");
        assert_eq('manual_review', $res1->data['outcome']);
        assert_true(!$txService->isTransactionSuccessful($failedTx), 'Failed root tx must never become successful');
        assert_eq(0, count($txService->getChildrenByTransactionId((int) $failedTx->id)), 'Must not append STATUS_SUCCESS child');
        assert_eq(0, $order1->paidInfoUpdateCalls);
        assert_true(has_log('warning', 'manual merchant review required'));
        assert_true((new CraftEventStore())->isCommitted($evt1['event_id']));

        // Case 2: Root purchase transaction is STATUS_REDIRECT with an existing STATUS_FAILED child
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $order2 = new Order();
        $order2->id = 802;
        $order2->totalPrice = 80.00;
        $order2->currency = 'USD';
        $order2->paymentCurrency = 'USD';

        $parentTx = new Transaction();
        $parentTx->gatewayId = 7;
        $parentTx->hash = 'tx_r9_fchild_' . $invoiceStatus;
        $parentTx->reference = 'inv_r9_fchild_' . $invoiceStatus;
        $parentTx->type = TransactionRecord::TYPE_PURCHASE;
        $parentTx->status = TransactionRecord::STATUS_REDIRECT;
        $parentTx->amount = 80.00;
        $parentTx->paymentAmount = 80.00;
        $parentTx->currency = 'USD';
        $parentTx->paymentCurrency = 'USD';
        $parentTx->setOrder($order2);
        $txService->add($parentTx);

        $failedChild = $txService->createTransaction(null, $parentTx);
        $failedChild->status = TransactionRecord::STATUS_FAILED;
        $failedChild->code = 'invoice.expired';
        $txService->add($failedChild);

        $liveInv2 = [
            'invoice_id' => $parentTx->reference,
            'project_id' => 'prj_craft_1',
            'status' => $invoiceStatus,
            'is_test' => true,
            'order' => ['external_id' => $parentTx->hash, 'amount' => '80.00', 'currency' => 'USD'],
        ];
        $gw2 = make_gateway(new MockTransport([json_response(200, $liveInv2)]));
        $evt2 = [
            'event_id' => 'evt_r9_failed_child_' . $invoiceStatus,
            'event_type' => $eventType,
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => $liveInv2,
        ];
        $signed2 = sign_webhook($evt2);
        set_webhook_request($signed2['raw'], $signed2['signature']);
        $res2 = $gw2->processWebHook();
        assert_eq(200, $res2->statusCode, "R9-A6-05 failed child ({$eventType}) must return 200");
        assert_eq('manual_review', $res2->data['outcome']);
        assert_true(!$txService->isTransactionSuccessful($parentTx), 'Tx with failed child must never become successful');
        assert_eq(1, count($txService->getChildrenByTransactionId((int) $parentTx->id)), 'Only original failed child must exist');
        assert_eq(0, $order2->paidInfoUpdateCalls);
        assert_true(has_log('warning', 'manual merchant review required'));
        assert_true((new CraftEventStore())->isCommitted($evt2['event_id']));

        // Case 3: Active redirect transaction whose Craft order is cancelled (dateCancelled !== null)
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $cancelledOrder = new Order();
        $cancelledOrder->id = 803;
        $cancelledOrder->totalPrice = 90.00;
        $cancelledOrder->currency = 'USD';
        $cancelledOrder->paymentCurrency = 'USD';
        $cancelledOrder->dateCancelled = new \DateTimeImmutable('2026-12-29T00:00:00Z');

        $cancelTx = new Transaction();
        $cancelTx->gatewayId = 7;
        $cancelTx->hash = 'tx_r9_cancelled_' . $invoiceStatus;
        $cancelTx->reference = 'inv_r9_cancelled_' . $invoiceStatus;
        $cancelTx->type = TransactionRecord::TYPE_PURCHASE;
        $cancelTx->status = TransactionRecord::STATUS_REDIRECT;
        $cancelTx->amount = 90.00;
        $cancelTx->paymentAmount = 90.00;
        $cancelTx->currency = 'USD';
        $cancelTx->paymentCurrency = 'USD';
        $cancelTx->setOrder($cancelledOrder);
        $txService->add($cancelTx);

        $liveInv3 = [
            'invoice_id' => $cancelTx->reference,
            'project_id' => 'prj_craft_1',
            'status' => $invoiceStatus,
            'is_test' => true,
            'order' => ['external_id' => $cancelTx->hash, 'amount' => '90.00', 'currency' => 'USD'],
        ];
        $gw3 = make_gateway(new MockTransport([json_response(200, $liveInv3)]));
        $evt3 = [
            'event_id' => 'evt_r9_cancelled_order_' . $invoiceStatus,
            'event_type' => $eventType,
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => $liveInv3,
        ];
        $signed3 = sign_webhook($evt3);
        set_webhook_request($signed3['raw'], $signed3['signature']);
        $res3 = $gw3->processWebHook();
        assert_eq(200, $res3->statusCode, "R9-A6-05 cancelled order ({$eventType}) must return 200");
        assert_eq('manual_review', $res3->data['outcome']);
        assert_eq('order_cancelled_manual_review', $res3->data['status']);
        assert_true(!$txService->isTransactionSuccessful($cancelTx), 'Cancelled order must never become successful');
        assert_eq(0, count($txService->getChildrenByTransactionId((int) $cancelTx->id)), 'Cancelled order must not get STATUS_SUCCESS child');
        assert_eq(0, $cancelledOrder->paidInfoUpdateCalls);
        assert_true(has_log('warning', 'manual merchant review required'));
        assert_true((new CraftEventStore())->isCommitted($evt3['event_id']));
    }

    // Case 4: ACTION_CANCEL_ORDER (invoice.expired) on root STATUS_FAILED or cancelled order does NOT append duplicate failed child
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order4 = new Order();
    $order4->id = 804;
    $order4->totalPrice = 30.00;
    $order4->currency = 'USD';
    $order4->paymentCurrency = 'USD';

    $alreadyFailedRoot = new Transaction();
    $alreadyFailedRoot->gatewayId = 7;
    $alreadyFailedRoot->hash = 'tx_r9_exp_failed';
    $alreadyFailedRoot->reference = 'inv_r9_exp_failed';
    $alreadyFailedRoot->type = TransactionRecord::TYPE_PURCHASE;
    $alreadyFailedRoot->status = TransactionRecord::STATUS_FAILED;
    $alreadyFailedRoot->paymentAmount = 30.00;
    $alreadyFailedRoot->paymentCurrency = 'USD';
    $alreadyFailedRoot->setOrder($order4);
    $txService->add($alreadyFailedRoot);

    $expLive = [
        'invoice_id' => 'inv_r9_exp_failed',
        'project_id' => 'prj_craft_1',
        'status' => 'expired',
        'is_test' => true,
        'order' => ['external_id' => 'tx_r9_exp_failed', 'amount' => '30.00', 'currency' => 'USD'],
    ];
    $gw4 = make_gateway(new MockTransport([json_response(200, $expLive)]));
    $signed4 = sign_webhook([
        'event_id' => 'evt_r9_exp_on_failed_root',
        'event_type' => 'invoice.expired',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => $expLive,
    ]);
    set_webhook_request($signed4['raw'], $signed4['signature']);
    $res4 = $gw4->processWebHook();
    assert_eq(200, $res4->statusCode);
    assert_eq('already_failed', $res4->data['status']);
    assert_eq(0, count($txService->getChildrenByTransactionId((int) $alreadyFailedRoot->id)), 'Root STATUS_FAILED must not gain another failed child');
    assert_true((new CraftEventStore())->isCommitted('evt_r9_exp_on_failed_root'));
}

// ── R10-A4-03 & R10-A4-09 Regressions ─────────────────────────────────────────

function test_r10_a4_03_4xx_permanent_mismatches_and_foreign_invoices_return_200_while_transient_retries(): void
{
    // 1. Non-transient 4xx (400, 403, 404, 410) on invoice reverse-verification -> HTTP 200 manual_review + dedup committed
    foreach ([400, 403, 404, 410] as $statusCode) {
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $order = new Order();
        $order->id = 900 + $statusCode;
        $order->totalPrice = 45.00;
        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'tx_r10_4xx_' . $statusCode;
        $tx->reference = 'inv_r10_4xx_' . $statusCode;
        $tx->status = TransactionRecord::STATUS_REDIRECT;
        $tx->paymentAmount = 45.00;
        $tx->paymentCurrency = 'USD';
        $tx->setOrder($order);
        $txService->add($tx);

        $gw = make_gateway(new MockTransport([
            json_response($statusCode, [
                'type' => 'https://paymos.io/docs/errors/codes#not_found',
                'title' => 'Client Error',
                'status' => $statusCode,
                'detail' => 'Permanent error',
                'code' => 'client_error',
            ]),
        ]));
        $eventId = 'evt_r10_inv_4xx_' . $statusCode;
        $signed = sign_webhook([
            'event_id' => $eventId,
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => [
                'invoice_id' => $tx->reference,
                'project_id' => 'prj_craft_1',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => $tx->hash, 'amount' => '45.00', 'currency' => 'USD'],
            ],
        ]);
        set_webhook_request($signed['raw'], $signed['signature']);
        $res = $gw->processWebHook();
        assert_eq(200, $res->statusCode, "Invoice reverse-verify HTTP {$statusCode} must return 200");
        assert_eq('manual_review', $res->data['outcome']);
        assert_true((new CraftEventStore())->isCommitted($eventId));
        assert_true(!$txService->isTransactionSuccessful($tx));
        assert_true(has_log('warning', 'manual merchant review required'));
    }

    // 2. Transient 408 / 429 / 503 on reverse-verification -> HTTP 503 reverse_verification_unavailable + dedup NOT committed
    foreach ([408, 429, 503] as $transientCode) {
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $order = new Order();
        $order->id = 950;
        $order->totalPrice = 45.00;
        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'tx_r10_trans_' . $transientCode;
        $tx->reference = 'inv_r10_trans_' . $transientCode;
        $tx->status = TransactionRecord::STATUS_REDIRECT;
        $tx->paymentAmount = 45.00;
        $tx->paymentCurrency = 'USD';
        $tx->setOrder($order);
        $txService->add($tx);

        // MockTransport gets multiple identical transient responses in case php-sdk retries 429/503
        $transientResp = json_response($transientCode, [
            'type' => 'https://paymos.io/docs/errors/codes#transient',
            'title' => 'Transient',
            'status' => $transientCode,
            'detail' => 'Temporary issue',
            'code' => 'transient',
        ]);
        $gw = make_gateway(new MockTransport([$transientResp, $transientResp, $transientResp, $transientResp]));
        $eventId = 'evt_r10_trans_' . $transientCode;
        $signed = sign_webhook([
            'event_id' => $eventId,
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => [
                'invoice_id' => $tx->reference,
                'project_id' => 'prj_craft_1',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => $tx->hash, 'amount' => '45.00', 'currency' => 'USD'],
            ],
        ]);
        set_webhook_request($signed['raw'], $signed['signature']);
        $res = $gw->processWebHook();
        assert_problem_response($res, 503, 'reverse_verification_unavailable', 'Service Unavailable');
        assert_true(!(new CraftEventStore())->isCommitted($eventId));
    }

    // 3. Non-transient 404 on refund reverse-verification -> HTTP 200 manual_review + dedup committed
    reset_env();
    $txService = CommercePlugin::getInstance()->getTransactions();
    $order = new Order();
    $order->id = 960;
    $order->totalPrice = 50.00;
    $purchaseTx = new Transaction();
    $purchaseTx->gatewayId = 7;
    $purchaseTx->hash = 'tx_r10_ref_404';
    $purchaseTx->reference = 'inv_r10_ref_404';
    $purchaseTx->type = TransactionRecord::TYPE_PURCHASE;
    $purchaseTx->status = TransactionRecord::STATUS_SUCCESS;
    $purchaseTx->paymentAmount = 50.00;
    $purchaseTx->paymentCurrency = 'USD';
    $purchaseTx->setOrder($order);
    $txService->add($purchaseTx);
    $refundTx = $txService->createTransaction(null, $purchaseTx, TransactionRecord::TYPE_REFUND);
    $refundTx->status = TransactionRecord::STATUS_PROCESSING;
    $refundTx->reference = 'wdr_r10_404';
    $txService->add($refundTx);

    $gwRef404 = make_gateway(new MockTransport([
        json_response(404, [
            'type' => 'https://paymos.io/docs/errors/codes#not_found',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'Withdrawal not found',
            'code' => 'not_found',
        ]),
    ]));
    $signedRef404 = sign_webhook([
        'event_id' => 'evt_r10_ref_404',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'type' => 'refund',
            'withdrawal_id' => 'wdr_r10_404',
            'invoice_id' => 'inv_r10_ref_404',
            'status' => 'completed',
            'is_test' => true,
        ],
    ]);
    set_webhook_request($signedRef404['raw'], $signedRef404['signature']);
    $resRef404 = $gwRef404->processWebHook();
    assert_eq(200, $resRef404->statusCode);
    assert_eq('manual_review', $resRef404->data['outcome']);
    assert_true((new CraftEventStore())->isCommitted('evt_r10_ref_404'));

    // 4. Permanent mismatches (project_mismatch, invoice_mismatch, external_order_mismatch) -> HTTP 200 + dedup committed
    foreach ([
        'project_mismatch' => ['project_id' => 'prj_WRONG'],
        'invoice_mismatch' => ['invoice_id' => 'inv_OTHER'],
        'external_order_mismatch' => ['order' => ['external_id' => 'tx_OTHER', 'amount' => '30.00', 'currency' => 'USD']],
    ] as $expectedReason => $override) {
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $order = new Order();
        $order->id = 970;
        $order->totalPrice = 30.00;
        $tx = new Transaction();
        $tx->gatewayId = 7;
        $tx->hash = 'tx_perm_' . $expectedReason;
        $tx->reference = 'inv_perm_' . $expectedReason;
        $tx->status = TransactionRecord::STATUS_REDIRECT;
        $tx->paymentAmount = 30.00;
        $tx->paymentCurrency = 'USD';
        $tx->setOrder($order);
        $txService->add($tx);

        $baseInv = [
            'invoice_id' => $tx->reference,
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => $tx->hash, 'amount' => '30.00', 'currency' => 'USD'],
        ];
        $liveInv = array_merge($baseInv, $override);
        $gwPerm = make_gateway(new MockTransport([json_response(200, $liveInv)]));
        $eventId = 'evt_perm_' . $expectedReason;
        $signedPerm = sign_webhook([
            'event_id' => $eventId,
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => $baseInv,
        ]);
        set_webhook_request($signedPerm['raw'], $signedPerm['signature']);
        $resPerm = $gwPerm->processWebHook();
        assert_eq(200, $resPerm->statusCode, "Permanent mismatch {$expectedReason} must return 200");
        assert_eq('manual_review', $resPerm->data['outcome'], $expectedReason);
        assert_eq($expectedReason . '_manual_review', $resPerm->data['status'], $expectedReason);
        assert_true((new CraftEventStore())->isCommitted($eventId), $expectedReason);
        assert_true(!$txService->isTransactionSuccessful($tx), $expectedReason);
    }

    // 5. Foreign invoice.* (project mismatch OR foreign prefix) -> HTTP 200 ignored_foreign_invoice + dedup committed + 0 API calls
    reset_env();
    $transportForeign = new MockTransport([]);
    $gwForeign = make_gateway($transportForeign);
    foreach ([
        'evt_r10_foreign_prj' => [
            'invoice_id' => 'inv_foreign_prj',
            'project_id' => 'prj_other_999',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'tx_foreign_1', 'amount' => '20.00', 'currency' => 'USD'],
        ],
        'evt_r10_foreign_prefix' => [
            'invoice_id' => 'inv_foreign_woo',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'woo_order_42', 'amount' => '20.00', 'currency' => 'USD'],
        ],
    ] as $eid => $data) {
        $signedForeign = sign_webhook([
            'event_id' => $eid,
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => 1700000000,
            'data' => $data,
        ]);
        set_webhook_request($signedForeign['raw'], $signedForeign['signature']);
        $resF = $gwForeign->processWebHook();
        assert_eq(200, $resF->statusCode, $eid);
        assert_eq('ignored_foreign_invoice', $resF->data['outcome'], $eid);
        assert_true((new CraftEventStore())->isCommitted($eid), $eid);
    }
    assert_eq(0, count($transportForeign->requests()));

    // Genuine 32-char Craft Commerce Transaction::$hash commit race -> STILL returns 409 transaction_not_found
    $craftHash32 = md5('craft_commit_race_tx');
    $signedCraftRace = sign_webhook([
        'event_id' => 'evt_r10_craft_hash32_race',
        'event_type' => 'invoice.paid',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => [
            'invoice_id' => 'inv_craft_race_32',
            'project_id' => 'prj_craft_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => $craftHash32, 'amount' => '20.00', 'currency' => 'USD'],
        ],
    ]);
    set_webhook_request($signedCraftRace['raw'], $signedCraftRace['signature']);
    assert_problem_response($gwForeign->processWebHook(), 409, 'transaction_not_found', 'Conflict');
    assert_true(!(new CraftEventStore())->isCommitted('evt_r10_craft_hash32_race'));
}

function test_r10_a4_09_whsec_prefix_parity_in_settings_and_webhook(): void
{
    reset_env();

    // Settings validation rejects explicit mismatches and accepts matching + generic unprefixed whsec_*
    $liveBad = make_gateway(sandbox: false, webhookSecret: 'whsec_test_wrong');
    assert_true(!$liveBad->validate());
    assert_true($liveBad->getErrors('webhookSecret') !== []);

    $sbxBad = make_gateway(sandbox: true, webhookSecret: 'whsec_live_wrong');
    assert_true(!$sbxBad->validate());
    assert_true($sbxBad->getErrors('webhookSecret') !== []);

    $liveGood = make_gateway(sandbox: false, webhookSecret: 'whsec_live_ok');
    assert_true($liveGood->validate());
    $liveGeneric = make_gateway(sandbox: false, webhookSecret: 'whsec_generic_ok');
    assert_true($liveGeneric->validate());
    $sbxGood = make_gateway(sandbox: true, webhookSecret: 'whsec_test_ok');
    assert_true($sbxGood->validate());
    $sbxGeneric = make_gateway(sandbox: true, webhookSecret: 'whsec_generic_ok');
    assert_true($sbxGeneric->validate());

    // Runtime processWebHook rejects explicit whsec_* mismatch BEFORE dedup commit with 0 API calls
    $transport = new MockTransport([]);
    $gwMismatch = make_gateway($transport, sandbox: false, webhookSecret: 'whsec_test_wrong');
    $signed = sign_webhook([
        'event_id' => 'evt_r10_whsec_mismatch',
        'event_type' => 'invoice.confirming',
        'version' => 1,
        'occurred_at' => 1700000000,
        'data' => ['invoice_id' => 'inv_1', 'is_test' => false],
    ], 'whsec_test_wrong');
    set_webhook_request($signed['raw'], $signed['signature']);
    assert_problem_response($gwMismatch->processWebHook(), 500, 'webhook_environment_mismatch', 'Internal Server Error');
    assert_true(!(new CraftEventStore())->isCommitted('evt_r10_whsec_mismatch'));
    assert_eq(0, count($transport->requests()));
}

function test_class2_refund_guards_amount_currency_live_invoice_env_project_paid_over_and_response_parity(): void
{
    $makeParentAndChild = static function (): array {
        reset_env();
        $txService = CommercePlugin::getInstance()->getTransactions();
        $parent = new Transaction();
        $parent->gatewayId = 7;
        $parent->hash = 'parent_sec_100';
        $parent->reference = 'inv_sec_100';
        $parent->type = TransactionRecord::TYPE_PURCHASE;
        $parent->status = TransactionRecord::STATUS_SUCCESS;
        $parent->amount = 30.00;
        $parent->paymentAmount = 30.00;
        $parent->currency = 'USD';
        $parent->paymentCurrency = 'USD';
        $txService->add($parent);

        $child = $txService->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);
        $child->hash = 'child_sec_100';

        return [$parent, $child];
    };

    // 1. Partial, sub-cent, zero, negative, NaN, and INF refund amounts fail closed with 0 HTTP requests
    foreach ([15.00, 29.999, '29.99', 30.01, 0.0, -5.0, NAN, INF] as $badAmount) {
        [, $child] = $makeParentAndChild();
        $child->paymentAmount = $badAmount;
        $transport = new MockTransport([]);
        $res = make_gateway($transport)->refund($child);
        assert_true(!$res->isSuccessful() && !$res->isProcessing(), 'Bad refund amount must fail closed');
        assert_eq('amount_mismatch', $res->getCode());
        assert_eq(0, count($transport->requests()), 'Amount mismatch must fail before any API call');
    }

    // 2. Currency mismatch fails closed with 0 HTTP requests
    [, $childCur] = $makeParentAndChild();
    $childCur->paymentCurrency = 'EUR';
    $transportCur = new MockTransport([]);
    $resCur = make_gateway($transportCur)->refund($childCur);
    assert_true(!$resCur->isSuccessful() && !$resCur->isProcessing());
    assert_eq('currency_mismatch', $resCur->getCode());
    assert_eq(0, count($transportCur->requests()));

    // 3. Live invoice paid_over is explicitly rejected for full refund mode with 0 POST /v1/refunds
    [, $childOver] = $makeParentAndChild();
    $transportOver = new MockTransport([
        json_response(200, [
            'invoice_id' => 'inv_sec_100',
            'project_id' => 'prj_craft_1',
            'status' => 'paid_over',
            'is_test' => true,
            'order' => ['external_id' => 'parent_sec_100', 'amount' => '30.00', 'currency' => 'USD'],
        ]),
    ]);
    $resOver = make_gateway($transportOver)->refund($childOver);
    assert_true(!$resOver->isSuccessful() && !$resOver->isProcessing());
    assert_eq('overpayment_refund_unsupported', $resOver->getCode());
    assert_eq(1, count($transportOver->requests()), 'Must stop after GET /v1/invoices/{id} without calling POST /v1/refunds');
    assert_eq('GET', $transportOver->requests()[0]['method']);

    // 4. Non-paid live invoice statuses fail closed without calling POST /v1/refunds
    foreach (['pending', 'awaiting_client', 'confirming', 'expired', 'cancelled', 'underpaid'] as $badStatus) {
        [, $childSt] = $makeParentAndChild();
        $transportSt = new MockTransport([
            json_response(200, [
                'invoice_id' => 'inv_sec_100',
                'project_id' => 'prj_craft_1',
                'status' => $badStatus,
                'is_test' => true,
                'order' => ['external_id' => 'parent_sec_100', 'amount' => '30.00', 'currency' => 'USD'],
            ]),
        ]);
        $resSt = make_gateway($transportSt)->refund($childSt);
        assert_true(!$resSt->isSuccessful() && !$resSt->isProcessing(), "Status {$badStatus} must fail closed");
        assert_eq('invoice_not_refundable', $resSt->getCode());
        assert_eq(1, count($transportSt->requests()));
    }

    // 5. Live invoice is_test mismatch (cross-env or non-bool or missing) fails closed before POST /v1/refunds
    foreach ([
        ['sandbox' => false, 'invoice' => ['invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'paid', 'is_test' => true]],
        ['sandbox' => true, 'invoice' => ['invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'paid', 'is_test' => false]],
        ['sandbox' => true, 'invoice' => ['invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'paid', 'is_test' => 'true']],
        ['sandbox' => true, 'invoice' => ['invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'paid']],
    ] as $case) {
        [, $childEnv] = $makeParentAndChild();
        $transportEnv = new MockTransport([json_response(200, $case['invoice'])]);
        $resEnv = make_gateway($transportEnv, sandbox: $case['sandbox'])->refund($childEnv);
        assert_true(!$resEnv->isSuccessful() && !$resEnv->isProcessing());
        assert_eq('environment_mismatch', $resEnv->getCode());
        assert_eq(1, count($transportEnv->requests()));
    }

    // 6. Live invoice project_id mismatch fails closed before POST /v1/refunds
    [, $childProj] = $makeParentAndChild();
    $transportProj = new MockTransport([
        json_response(200, [
            'invoice_id' => 'inv_sec_100',
            'project_id' => 'prj_other_999',
            'status' => 'paid',
            'is_test' => true,
        ]),
    ]);
    $resProj = make_gateway($transportProj)->refund($childProj);
    assert_true(!$resProj->isSuccessful() && !$resProj->isProcessing());
    assert_eq('project_mismatch', $resProj->getCode());
    assert_eq(1, count($transportProj->requests()));

    // 7. Invalid refund response parity (is_test, project_id, invoice_id) fails closed
    $validLiveInvoice = [
        'invoice_id' => 'inv_sec_100',
        'project_id' => 'prj_craft_1',
        'status' => 'paid',
        'is_test' => false,
        'order' => ['external_id' => 'parent_sec_100', 'amount' => '30.00', 'currency' => 'USD'],
    ];
    foreach ([
        [
            'refund' => ['withdrawal_id' => 'wdr_bad_env', 'invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => true],
            'code' => 'environment_mismatch',
        ],
        [
            'refund' => ['withdrawal_id' => 'wdr_missing_env', 'invoice_id' => 'inv_sec_100', 'project_id' => 'prj_craft_1', 'status' => 'created'],
            'code' => 'environment_mismatch',
        ],
        [
            'refund' => ['withdrawal_id' => 'wdr_bad_proj', 'invoice_id' => 'inv_sec_100', 'project_id' => 'prj_evil', 'status' => 'created', 'is_test' => false],
            'code' => 'project_mismatch',
        ],
        [
            'refund' => ['withdrawal_id' => 'wdr_bad_inv', 'invoice_id' => 'inv_other_999', 'project_id' => 'prj_craft_1', 'status' => 'created', 'is_test' => false],
            'code' => 'invoice_mismatch',
        ],
    ] as $case) {
        [, $childResp] = $makeParentAndChild();
        $transportResp = new MockTransport([
            json_response(200, $validLiveInvoice),
            json_response(201, $case['refund']),
        ]);
        $resResp = make_gateway($transportResp, sandbox: false)->refund($childResp);
        assert_true(!$resResp->isSuccessful() && !$resResp->isProcessing(), 'Invalid refund response must fail closed');
        assert_eq($case['code'], $resResp->getCode());
    }

    // 8. Valid live full refund with exact amount/currency/env/project/invoice parity succeeds
    [, $childOk] = $makeParentAndChild();
    $childOk->paymentAmount = '30.00';
    $transportOk = new MockTransport([
        json_response(200, $validLiveInvoice),
        json_response(201, [
            'withdrawal_id' => 'wdr_ok_live_100',
            'invoice_id' => 'inv_sec_100',
            'project_id' => 'prj_craft_1',
            'status' => 'created',
            'is_test' => false,
        ]),
    ]);
    $resOk = make_gateway($transportOk, sandbox: false)->refund($childOk);
    assert_true($resOk->isProcessing());
    assert_eq('wdr_ok_live_100', $resOk->getTransactionReference());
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
