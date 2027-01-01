<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\gateways;

use Craft;
use craft\commerce\base\Gateway as BaseGateway;
use craft\commerce\base\RequestResponseInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\payments\BasePaymentForm;
use craft\commerce\models\payments\OffsitePaymentForm;
use craft\commerce\models\PaymentSource;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as CommercePlugin;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\App;
use craft\web\Response as WebResponse;
use craft\web\View;
use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\CraftCommerce\responses\PaymosResponse;
use Paymos\CraftCommerce\services\CraftEventStore;
use Paymos\CraftCommerce\services\PaymosMapper;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\CredentialSet;
use Paymos\Plugin\InvoiceReplacement;
use Paymos\Plugin\InvoiceReplacementResult;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Webhook\WebhookEvent;
use Paymos\Webhook\WebhookEventProcessor;
use Paymos\Webhook\WebhookVerifier;
use yii\base\NotSupportedException;

/**
 * Paymos Stablecoin Checkout gateway for Craft Commerce 5.x.
 */
class Gateway extends BaseGateway
{
    public const MAX_WEBHOOK_BODY_BYTES = 1048576; // 1 MiB
    private const LOG_CATEGORY = 'paymos-commerce';
    private const PROBLEM_CONTENT_TYPE = 'application/problem+json; charset=utf-8';
    private const PROBLEM_TYPE_BASE = 'https://paymos.io/docs/errors/codes#';
    private const MAX_LOG_MESSAGE_LENGTH = 500;

    /** @var array<int, string> */
    private const HTTP_STATUS_TITLES = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        413 => 'Payload Too Large',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    private ?string $_apiKey = null;
    private ?string $_apiSecret = null;
    private ?string $_projectId = null;
    private ?string $_webhookSecret = null;
    private ?string $_defaultNetwork = null;
    private ?string $_apiBaseUrl = CredentialSet::DEFAULT_BASE_URL;

    public static function displayName(): string
    {
        return Craft::t('paymos-commerce', 'Paymos Stablecoin Checkout');
    }

    public function getApiKey(bool $parse = true): ?string
    {
        return self::parseEnvString($this->_apiKey, $parse);
    }

    public function setApiKey(?string $value): void
    {
        $this->_apiKey = $value;
    }

    public function getApiSecret(bool $parse = true): ?string
    {
        return self::parseEnvString($this->_apiSecret, $parse);
    }

    public function setApiSecret(?string $value): void
    {
        $this->_apiSecret = $value;
    }

    public function getProjectId(bool $parse = true): ?string
    {
        return self::parseEnvString($this->_projectId, $parse);
    }

    public function setProjectId(?string $value): void
    {
        $this->_projectId = $value;
    }

    public function getWebhookSecret(bool $parse = true): ?string
    {
        return self::parseEnvString($this->_webhookSecret, $parse);
    }

    public function setWebhookSecret(?string $value): void
    {
        $this->_webhookSecret = $value;
    }

    public function getDefaultNetwork(bool $parse = true): ?string
    {
        return self::parseEnvString($this->_defaultNetwork, $parse);
    }

    public function setDefaultNetwork(?string $value): void
    {
        $this->_defaultNetwork = $value;
    }

    public function getApiBaseUrl(bool $parse = true): string
    {
        $val = self::parseEnvString($this->_apiBaseUrl, $parse);

        return ($val !== null && trim($val) !== '')
            ? rtrim(trim($val), '/')
            : CredentialSet::DEFAULT_BASE_URL;
    }

    public function setApiBaseUrl(?string $value): void
    {
        $this->_apiBaseUrl = $value;
    }

    public function getSettings(): array
    {
        $settings = parent::getSettings();
        $settings['apiKey'] = $this->getApiKey(false);
        $settings['apiSecret'] = $this->getApiSecret(false);
        $settings['projectId'] = $this->getProjectId(false);
        $settings['webhookSecret'] = $this->getWebhookSecret(false);
        $settings['defaultNetwork'] = $this->getDefaultNetwork(false);
        $settings['apiBaseUrl'] = $this->getApiBaseUrl(false);

        return $settings;
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['apiKey', 'apiSecret', 'projectId'], 'required'];
        $rules[] = [['webhookSecret', 'defaultNetwork', 'apiBaseUrl'], 'safe'];
        $rules[] = ['apiKey', 'validateApiKey'];
        $rules[] = ['apiSecret', 'validateApiSecret'];
        $rules[] = ['projectId', 'validateProjectId'];
        $rules[] = ['webhookSecret', 'validateWebhookSecret', 'skipOnEmpty' => false];
        $rules[] = ['defaultNetwork', 'validateDefaultNetwork', 'skipOnEmpty' => false];
        $rules[] = ['apiBaseUrl', 'validateApiBaseUrl', 'skipOnEmpty' => false];

        return $rules;
    }

    public function validateApiKey(string $attribute): void
    {
        $value = $this->getApiKey();
        if ($value === null || trim($value) === '') {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Key must resolve to a non-empty Paymos Payment key (pk_test_* or pk_live_*).'));

            return;
        }

        $trimmed = trim($value);
        if (strlen($trimmed) > 512 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Key contains invalid characters or exceeds the maximum length.'));

            return;
        }

        if (str_starts_with($trimmed, 'rk_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Payout keys (rk_*) cannot be used here. Provide a Payment key starting with pk_test_ or pk_live_.'));

            return;
        }

        if (!str_starts_with($trimmed, 'pk_test_') && !str_starts_with($trimmed, 'pk_live_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Key must start with pk_test_ (Sandbox) or pk_live_ (Production).'));
        }
    }

    public function validateApiSecret(string $attribute): void
    {
        $value = $this->getApiSecret();
        if ($value === null || trim($value) === '') {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Secret must resolve to a non-empty Paymos secret (sk_test_* or sk_live_*).'));

            return;
        }

        $trimmed = trim($value);
        if (strlen($trimmed) > 512 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Secret contains invalid characters or exceeds the maximum length.'));

            return;
        }

        if (!str_starts_with($trimmed, 'sk_test_') && !str_starts_with($trimmed, 'sk_live_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Secret must start with sk_test_ (Sandbox) or sk_live_ (Production).'));

            return;
        }

        $apiKey = trim((string) $this->getApiKey());
        if (str_starts_with($apiKey, 'pk_test_') && !str_starts_with($trimmed, 'sk_test_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Sandbox API Key (pk_test_*) must be paired with a Sandbox API Secret (sk_test_*).'));
        } elseif (str_starts_with($apiKey, 'pk_live_') && !str_starts_with($trimmed, 'sk_live_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Production API Key (pk_live_*) must be paired with a Production API Secret (sk_live_*).'));
        }
    }

    public function validateProjectId(string $attribute): void
    {
        $value = $this->getProjectId();
        if ($value === null || trim($value) === '') {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Project ID must resolve to a non-empty Paymos Project ID (prj_*).'));

            return;
        }

        $trimmed = trim($value);
        if (strlen($trimmed) > 512 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || !str_starts_with($trimmed, 'prj_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Project ID must start with prj_ (find it under Projects in the Paymos Dashboard).'));
        }
    }

    public function validateWebhookSecret(string $attribute): void
    {
        $raw = $this->getWebhookSecret(false);
        if ($raw === null || trim($raw) === '') {
            return;
        }

        $value = $this->getWebhookSecret();
        if ($value === null || trim($value) === '') {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Webhook Secret environment variable could not be resolved to a non-empty string.'));

            return;
        }

        $trimmed = trim($value);
        if (strlen($trimmed) > 512 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || !str_starts_with($trimmed, 'whsec_')) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Webhook Secret must start with whsec_.'));

            return;
        }

        $apiKey = trim((string) $this->getApiKey());
        if (!self::isWebhookSecretCompatibleWithApiKey($trimmed, $apiKey)) {
            if (str_starts_with($apiKey, 'pk_live_')) {
                $this->addError($attribute, Craft::t('paymos-commerce', 'Production API Key (pk_live_*) cannot be paired with a Sandbox Webhook Secret (whsec_test_*).'));
            } else {
                $this->addError($attribute, Craft::t('paymos-commerce', 'Sandbox API Key (pk_test_*) cannot be paired with a Production Webhook Secret (whsec_live_*).'));
            }
        }
    }

    public function validateDefaultNetwork(string $attribute): void
    {
        $raw = $this->getDefaultNetwork(false);
        if ($raw === null || trim($raw) === '') {
            return;
        }

        $value = $this->getDefaultNetwork();
        if ($value === null) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Default Network environment variable could not be resolved to a string.'));

            return;
        }

        $trimmed = trim($value);
        if ($trimmed !== '' && !PaymosMapper::isSupportedDepositNetwork($trimmed)) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'Default Network must be empty or one of the 13 canonical Paymos deposit networks.'));
        }
    }

    public function validateApiBaseUrl(string $attribute): void
    {
        $value = $this->getApiBaseUrl();
        if (!PaymosMapper::isAllowedApiBaseUrl($value)) {
            $this->addError($attribute, Craft::t('paymos-commerce', 'API Base URL must be the canonical Paymos origin (https://api.paymos.io).'));
        }
    }

    public function getPaymentTypeOptions(): array
    {
        return [
            'purchase' => Craft::t('commerce', 'Purchase (Authorize and Capture Immediately)'),
        ];
    }

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('paymos-commerce/gatewaySettings', [
            'gateway' => $this,
            'networks' => PaymosMapper::SUPPORTED_NETWORKS,
        ]);
    }

    public function getPaymentFormModel(): BasePaymentForm
    {
        return new OffsitePaymentForm();
    }

    public function getPaymentFormHtml(array $params): ?string
    {
        $view = Craft::$app->getView();
        $previousMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        try {
            return $view->renderTemplate('paymos-commerce/paymentForm', array_merge([
                'gateway' => $this,
            ], $params));
        } finally {
            $view->setTemplateMode($previousMode);
        }
    }

    public function supportsAuthorize(): bool
    {
        return false;
    }

    public function supportsCapture(): bool
    {
        return false;
    }

    public function supportsCompleteAuthorize(): bool
    {
        return false;
    }

    public function supportsCompletePurchase(): bool
    {
        return true;
    }

    public function supportsPaymentSources(): bool
    {
        return false;
    }

    public function supportsPurchase(): bool
    {
        return true;
    }

    public function supportsPartialPayment(): bool
    {
        return false;
    }

    public function cpPaymentsEnabled(): bool
    {
        return false;
    }

    public function supportsRefund(): bool
    {
        return true;
    }

    public function supportsPartialRefund(): bool
    {
        return false;
    }

    public function supportsWebhooks(): bool
    {
        return true;
    }

    /**
     * Prevent concurrent or duplicate full refunds while a refund is already
     * processing, completed, or awaiting manual review after a rewind.
     */
    public function transactionSupportsRefund(Transaction $transaction): bool
    {
        if (!$this->isOwnedTransaction($transaction)) {
            return false;
        }

        if (trim((string) $transaction->reference) === '') {
            return false;
        }

        if ($transaction->id === null) {
            return true;
        }

        $children = CommercePlugin::getInstance()
            ->getTransactions()
            ->getChildrenByTransactionId((int) $transaction->id);

        $failedRefs = [];
        $processingRefs = [];
        foreach ($children as $child) {
            if ($child->type !== TransactionRecord::TYPE_REFUND) {
                continue;
            }
            if ($child->status === TransactionRecord::STATUS_SUCCESS) {
                return false;
            }
            if ($child->code === 'withdrawal.completion_rewound') {
                return false;
            }
            $ref = trim((string) $child->reference);
            if ($child->status === TransactionRecord::STATUS_FAILED && $ref !== '') {
                $failedRefs[$ref] = true;
            } elseif ($child->status === TransactionRecord::STATUS_PROCESSING) {
                if ($ref === '') {
                    return false;
                }
                $processingRefs[$ref] = true;
            }
        }

        foreach (array_keys($processingRefs) as $ref) {
            if (!isset($failedRefs[$ref])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Provide Craft Commerce's webhook mutex lock key (`commerceTransaction:{hash}`)
     * without trusting the unverified payload for any state mutation.
     */
    public function getTransactionHashFromWebhook(): ?string
    {
        try {
            $rawBody = (string) Craft::$app->getRequest()->getRawBody();
            if ($rawBody === '' || strlen($rawBody) > self::MAX_WEBHOOK_BODY_BYTES) {
                return null;
            }

            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded) || array_is_list($decoded)) {
                return null;
            }

            $eventType = strtolower(trim((string) ($decoded['event_type'] ?? '')));
            $data = isset($decoded['data']) && is_array($decoded['data']) && !array_is_list($decoded['data'])
                ? $decoded['data']
                : [];

            if (str_starts_with($eventType, 'invoice.')) {
                $externalId = is_array($data['order'] ?? null) ? ($data['order']['external_id'] ?? null) : null;
                if (is_string($externalId) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $externalId) === 1) {
                    return $externalId;
                }

                $invoiceId = $data['invoice_id'] ?? null;
                if (is_string($invoiceId) && trim($invoiceId) !== '') {
                    $tx = CommercePlugin::getInstance()->getTransactions()->getTransactionByReference(trim($invoiceId));
                    if ($tx !== null && $this->isOwnedTransaction($tx) && is_string($tx->hash) && $tx->hash !== '') {
                        return $tx->hash;
                    }
                }

                return null;
            }

            if (str_starts_with($eventType, 'withdrawal.') && strtolower(trim((string) ($data['type'] ?? ''))) === 'refund') {
                $ext = $data['external_order_id'] ?? null;
                if (is_string($ext)) {
                    $parentHash = PaymosMapper::parseParentHashFromRefundExternalOrderId($ext);
                    if ($parentHash !== null) {
                        return $parentHash;
                    }
                }

                $withdrawalId = $data['withdrawal_id'] ?? null;
                if (is_string($withdrawalId) && trim($withdrawalId) !== '') {
                    $tx = CommercePlugin::getInstance()->getTransactions()->getTransactionByReference(trim($withdrawalId));
                    if ($tx !== null && $this->isOwnedTransaction($tx)) {
                        $parentHash = $tx->getParent()?->hash;
                        if (is_string($parentHash) && $parentHash !== '') {
                            return $parentHash;
                        }
                        if (is_string($tx->hash) && $tx->hash !== '') {
                            return $tx->hash;
                        }
                    }
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function authorize(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface
    {
        throw new NotSupportedException('Paymos uses immediate hosted stablecoin settlement (purchase).');
    }

    public function capture(Transaction $transaction, string $reference): RequestResponseInterface
    {
        throw new NotSupportedException('Paymos settles payments immediately without separate capture.');
    }

    public function completeAuthorize(Transaction $transaction): RequestResponseInterface
    {
        throw new NotSupportedException('Paymos does not support separate authorization completion.');
    }

    public function createPaymentSource(BasePaymentForm $sourceData, int $customerId): PaymentSource
    {
        throw new NotSupportedException('Paymos does not store reusable card payment sources.');
    }

    public function deletePaymentSource(string $token): bool
    {
        return false;
    }

    public function purchase(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface
    {
        try {
            if (!$this->isOwnedTransaction($transaction)) {
                Craft::warning('Refused Paymos purchase for transaction belonging to a different gateway.', self::LOG_CATEGORY);

                return PaymosResponse::failure('Transaction does not belong to this Paymos gateway.', '', [], 'gateway_mismatch');
            }

            $client = $this->createClient();
            $order = $transaction->getOrder();

            if ($order !== null) {
                $replacementFailure = $this->closePriorOpenInvoices($order, $transaction, $client);
                if ($replacementFailure !== null) {
                    return $replacementFailure;
                }
            }

            $paymentCurrency = strtoupper(trim((string) $transaction->paymentCurrency));
            $currencyDecimals = $this->resolveCurrencyDecimals($paymentCurrency);

            $lineItems = [];
            if (
                $order !== null
                && strtoupper(trim((string) $order->currency)) === $paymentCurrency
            ) {
                try {
                    foreach ($order->getLineItems() as $item) {
                        $lineItems[] = [
                            'title' => (string) $item->getDescription(),
                            'description' => $item->note ? (string) $item->note : null,
                            'quantity' => (int) $item->qty,
                            'unitAmount' => PaymosMapper::formatNonNegativeDecimalAmount($item->salePrice, $currencyDecimals),
                        ];
                    }
                } catch (\InvalidArgumentException $e) {
                    Craft::info('Omitting Paymos invoice products[] due to non-standard line item price: ' . $this->redactForLog($e->getMessage()), self::LOG_CATEGORY);
                    $lineItems = [];
                }
            }

            $defaultNetwork = $this->getDefaultNetwork();
            if (
                $defaultNetwork !== null
                && trim($defaultNetwork) !== ''
                && PaymosMapper::isCryptoCurrency($paymentCurrency)
                && !PaymosMapper::isNetworkCompatibleWithCurrency($paymentCurrency, $defaultNetwork)
            ) {
                Craft::info(
                    sprintf('Omitting incompatible defaultNetwork "%s" for crypto currency "%s".', $defaultNetwork, $paymentCurrency),
                    self::LOG_CATEGORY
                );
            }

            $clientId = $order !== null
                ? PaymosMapper::sanitizeClientId(
                    is_string($order->reference ?? null) && trim($order->reference) !== ''
                        ? $order->reference
                        : ($order->id !== null ? 'craft-order-' . $order->id : null)
                )
                : null;

            $payload = PaymosMapper::buildInvoicePayload(
                projectId: (string) $this->getProjectId(),
                amount: $transaction->paymentAmount,
                currency: $paymentCurrency,
                externalOrderId: (string) $transaction->hash,
                defaultNetwork: $defaultNetwork,
                clientId: $clientId,
                lineItems: $lineItems,
                currencyDecimals: $currencyDecimals
            );

            $invoice = $client->invoices()->create($payload);

            $invoiceId = is_string($invoice['invoice_id'] ?? null) ? trim($invoice['invoice_id']) : '';
            $checkoutUrl = PaymosMapper::extractCheckoutUrl($invoice);
            if ($invoiceId === '' || $checkoutUrl === null) {
                Craft::error('Paymos invoice creation returned an invalid invoice_id or untrusted payment_url.', self::LOG_CATEGORY);

                return PaymosResponse::failure(
                    'Unable to start Paymos checkout right now. Please try again.',
                    $invoiceId,
                    [],
                    'invalid_invoice_response'
                );
            }

            return PaymosResponse::redirectTo($checkoutUrl, $invoiceId, $invoice);
        } catch (ApiException $e) {
            Craft::error(sprintf('Paymos API error during purchase (%d %s): %s', $e->statusCode(), $e->errorCode(), $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to start Paymos checkout right now. Please try again.',
                '',
                [],
                $e->errorCode() !== '' ? $e->errorCode() : (string) $e->statusCode()
            );
        } catch (\Throwable $e) {
            Craft::error(sprintf('Unexpected error during Paymos purchase: %s', $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to start Paymos checkout right now. Please try again.',
                '',
                [],
                'gateway_error'
            );
        }
    }

    public function completePurchase(Transaction $transaction): RequestResponseInterface
    {
        $invoiceId = trim((string) $transaction->reference);
        try {
            if (!$this->isOwnedTransaction($transaction)) {
                Craft::warning('Refused Paymos completePurchase for transaction belonging to a different gateway.', self::LOG_CATEGORY);

                return PaymosResponse::failure('Transaction does not belong to this Paymos gateway.', '', [], 'gateway_mismatch');
            }

            if ($invoiceId === '') {
                return PaymosResponse::failure('Missing Paymos invoice reference on transaction.', '', [], 'missing_reference');
            }

            $config = $this->createClientConfig();
            $client = $this->createClientFromConfig($config);
            $invoice = $client->invoices()->get($invoiceId);

            $verifyError = PaymosMapper::verifyFetchedInvoice(
                $invoice,
                $invoiceId,
                trim((string) $this->getProjectId()),
                (string) $transaction->hash,
                $config->isSandbox()
            );
            if ($verifyError !== null) {
                Craft::error(
                    sprintf('Paymos completePurchase reverse-verification failed (%s) for invoice %s.', $verifyError, $invoiceId),
                    self::LOG_CATEGORY
                );

                return PaymosResponse::failure(
                    'Payment verification failed; manual review required.',
                    $invoiceId,
                    [],
                    $verifyError
                );
            }

            $status = strtolower(trim((string) ($invoice['status'] ?? '')));
            $outcome = PaymosMapper::mapInvoiceOutcome(null, $status);

            if ($outcome === 'success') {
                $amountCheck = $this->verifyLiveOrderAmount($transaction, $invoice, null);
                if ($amountCheck !== null) {
                    Craft::error($amountCheck, self::LOG_CATEGORY);

                    return PaymosResponse::failure(
                        'Payment amount does not match the current order; manual review required.',
                        $invoiceId,
                        [],
                        'amount_mismatch'
                    );
                }

                return PaymosResponse::success($invoiceId, $invoice, 'Paymos invoice settled.');
            }

            // NEVER return PaymosResponse::processing() from completePurchase():
            // Craft Commerce 5 calls $order->markAsComplete() on STATUS_PROCESSING.
            if ($outcome === 'pending') {
                $checkoutUrl = PaymosMapper::extractCheckoutUrl($invoice);
                if ($checkoutUrl !== null) {
                    return PaymosResponse::redirectTo($checkoutUrl, $invoiceId, $invoice);
                }

                return PaymosResponse::failure(
                    'Payment is not yet confirmed.',
                    $invoiceId,
                    [],
                    $status !== '' ? $status : 'payment_pending'
                );
            }

            return PaymosResponse::failure(
                'Payment was not completed.',
                $invoiceId,
                [],
                $status !== '' ? $status : 'payment_failed'
            );
        } catch (ApiException $e) {
            Craft::error(sprintf('Paymos API error during completePurchase (%d %s) for %s: %s', $e->statusCode(), $e->errorCode(), $invoiceId, $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to verify Paymos payment status right now. Please try again.',
                $invoiceId,
                [],
                $e->errorCode() !== '' ? $e->errorCode() : (string) $e->statusCode()
            );
        } catch (\Throwable $e) {
            Craft::error(sprintf('Unexpected error during Paymos completePurchase for %s: %s', $invoiceId, $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to verify Paymos payment status right now. Please try again.',
                $invoiceId,
                [],
                'gateway_error'
            );
        }
    }

    public function refund(Transaction $transaction): RequestResponseInterface
    {
        $parent = $transaction->getParent();
        $invoiceId = trim((string) ($parent?->reference ?? $transaction->reference));

        try {
            if (!$this->isOwnedTransaction($transaction) || ($parent !== null && !$this->isOwnedTransaction($parent))) {
                Craft::warning('Refused Paymos refund for transaction belonging to a different gateway.', self::LOG_CATEGORY);

                return PaymosResponse::failure('Transaction does not belong to this Paymos gateway.', '', [], 'gateway_mismatch');
            }

            if ($invoiceId === '') {
                return PaymosResponse::failure('Cannot refund: missing original Paymos invoice ID.', '', [], 'missing_reference');
            }

            if ($parent !== null && !$this->transactionSupportsRefund($parent)) {
                return PaymosResponse::failure(
                    'A refund is already in progress or has already been completed for this transaction.',
                    $invoiceId,
                    [],
                    'refund_already_exists'
                );
            }

            $parentCurrency = null;
            $parentAmount = null;
            if ($parent !== null) {
                $refundCurrency = strtoupper(trim((string) $transaction->paymentCurrency));
                $parentCurrency = strtoupper(trim((string) $parent->paymentCurrency));
                if ($refundCurrency === '' || $parentCurrency === '' || $refundCurrency !== $parentCurrency) {
                    Craft::warning(
                        sprintf('Refused Paymos refund for invoice %s: currency mismatch (%s vs %s).', $invoiceId, $refundCurrency, $parentCurrency),
                        self::LOG_CATEGORY
                    );

                    return PaymosResponse::failure(
                        'Refund currency must match the original transaction currency.',
                        $invoiceId,
                        [],
                        'currency_mismatch'
                    );
                }

                $decimals = $this->resolveCurrencyDecimals($parentCurrency);
                $refundAmount = self::normalizeStrictPositiveDecimal($transaction->paymentAmount, $decimals);
                $parentAmount = self::normalizeStrictPositiveDecimal($parent->paymentAmount, $decimals);
                if ($refundAmount === null || $parentAmount === null || !AmountGuard::amountsEqual($refundAmount, $parentAmount)) {
                    Craft::warning(
                        sprintf(
                            'Refused Paymos refund for invoice %s: partial or mismatched refund amount (%s vs %s %s).',
                            $invoiceId,
                            $refundAmount ?? 'invalid',
                            $parentAmount ?? 'invalid',
                            $parentCurrency
                        ),
                        self::LOG_CATEGORY
                    );

                    return PaymosResponse::failure(
                        'Paymos only supports full refunds matching the original transaction amount.',
                        $invoiceId,
                        [],
                        'amount_mismatch'
                    );
                }
            }

            $config = $this->createClientConfig();
            $client = $this->createClientFromConfig($config);
            $expectedIsTest = $config->isSandbox();
            $configuredProjectId = trim((string) $this->getProjectId());

            $invoice = $client->invoices()->get($invoiceId);

            if (array_key_exists('invoice_id', $invoice) && (!is_string($invoice['invoice_id']) || trim($invoice['invoice_id']) !== $invoiceId)) {
                Craft::error(sprintf('Refused Paymos refund: live invoice_id mismatch for %s.', $invoiceId), self::LOG_CATEGORY);

                return PaymosResponse::failure(
                    'Live Paymos invoice identifier does not match the transaction.',
                    $invoiceId,
                    [],
                    'invoice_mismatch'
                );
            }

            if (!array_key_exists('is_test', $invoice) || !is_bool($invoice['is_test']) || $invoice['is_test'] !== $expectedIsTest) {
                Craft::error(
                    sprintf('Refused Paymos refund for invoice %s: live invoice environment mismatch (expected is_test=%s).', $invoiceId, $expectedIsTest ? 'true' : 'false'),
                    self::LOG_CATEGORY
                );

                return PaymosResponse::failure(
                    'Invoice environment does not match this Paymos gateway configuration.',
                    $invoiceId,
                    [],
                    'environment_mismatch'
                );
            }

            if ($configuredProjectId !== '') {
                $invoiceProjectId = is_string($invoice['project_id'] ?? null) ? trim($invoice['project_id']) : '';
                if ($invoiceProjectId === '' || $invoiceProjectId !== $configuredProjectId) {
                    Craft::error(sprintf('Refused Paymos refund for invoice %s: live invoice project_id mismatch.', $invoiceId), self::LOG_CATEGORY);

                    return PaymosResponse::failure(
                        'Invoice project does not match this Paymos gateway configuration.',
                        $invoiceId,
                        [],
                        'project_mismatch'
                    );
                }
            }

            $invoiceStatus = strtolower(trim((string) ($invoice['status'] ?? '')));
            if ($invoiceStatus !== 'paid') {
                $errorCode = $invoiceStatus === 'paid_over' ? 'overpayment_refund_unsupported' : 'invoice_not_refundable';
                Craft::warning(
                    sprintf('Refused Paymos full refund for invoice %s: live status is "%s" (requires "paid").', $invoiceId, $invoiceStatus !== '' ? $invoiceStatus : 'unknown'),
                    self::LOG_CATEGORY
                );

                return PaymosResponse::failure(
                    $invoiceStatus === 'paid_over'
                        ? 'Overpaid invoices cannot be refunded in full mode from Craft Commerce; process the refund in the Paymos Dashboard.'
                        : 'Paymos invoice is not in a refundable paid state.',
                    $invoiceId,
                    [],
                    $errorCode
                );
            }

            if ($parent !== null && $parentAmount !== null && $parentCurrency !== null && is_array($invoice['order'] ?? null)) {
                if (array_key_exists('currency', $invoice['order'])) {
                    $invoiceCurrency = is_string($invoice['order']['currency']) ? strtoupper(trim($invoice['order']['currency'])) : '';
                    if ($invoiceCurrency === '' || $invoiceCurrency !== $parentCurrency) {
                        Craft::warning(sprintf('Refused Paymos refund for invoice %s: live invoice currency mismatch.', $invoiceId), self::LOG_CATEGORY);

                        return PaymosResponse::failure(
                            'Live Paymos invoice currency does not match the original transaction.',
                            $invoiceId,
                            [],
                            'currency_mismatch'
                        );
                    }
                }
                if (array_key_exists('amount', $invoice['order'])) {
                    $invoiceOrderAmount = is_scalar($invoice['order']['amount']) ? (string) $invoice['order']['amount'] : '';
                    if (!AmountGuard::amountsEqual($invoiceOrderAmount, $parentAmount)) {
                        Craft::warning(sprintf('Refused Paymos refund for invoice %s: live invoice amount mismatch.', $invoiceId), self::LOG_CATEGORY);

                        return PaymosResponse::failure(
                            'Live Paymos invoice amount does not match the original transaction.',
                            $invoiceId,
                            [],
                            'amount_mismatch'
                        );
                    }
                }
            }

            // Full-only refund: attempt 0 uses craft_refund_{parentHash} so timeout retries reuse
            // the exact same key; retries after confirmed failed/cancelled withdrawals increment
            // to craft_refund_{parentHash}_r{attempt} so Paymos creates a new withdrawal.
            $parentHash = trim((string) ($parent?->hash ?? $transaction->hash));
            $retryAttempt = $this->countConfirmedFailedRefundWithdrawals($parent, $invoiceId);
            $externalOrderId = PaymosMapper::buildRefundExternalOrderId($parentHash, $retryAttempt);

            $refund = $client->refunds()->create($invoiceId, 'full', $externalOrderId);

            $refundId = is_string($refund['withdrawal_id'] ?? null) ? trim($refund['withdrawal_id']) : '';
            if ($refundId === '') {
                Craft::error(sprintf('Paymos refund create response for %s missing withdrawal_id.', $invoiceId), self::LOG_CATEGORY);

                return PaymosResponse::failure(
                    'Paymos returned an invalid refund response.',
                    $invoiceId,
                    [],
                    'invalid_refund_response'
                );
            }

            if (!array_key_exists('is_test', $refund) || !is_bool($refund['is_test']) || $refund['is_test'] !== $expectedIsTest) {
                Craft::error(
                    sprintf('Paymos refund create response for %s has missing or mismatched is_test (expected %s).', $invoiceId, $expectedIsTest ? 'true' : 'false'),
                    self::LOG_CATEGORY
                );

                return PaymosResponse::failure(
                    'Paymos returned a refund response for a different environment.',
                    $refundId,
                    [],
                    'environment_mismatch'
                );
            }

            if (array_key_exists('project_id', $refund) && $configuredProjectId !== '') {
                $refundProjectId = is_string($refund['project_id']) ? trim($refund['project_id']) : '';
                if ($refundProjectId === '' || $refundProjectId !== $configuredProjectId) {
                    Craft::error(sprintf('Paymos refund create response for %s has mismatched project_id.', $invoiceId), self::LOG_CATEGORY);

                    return PaymosResponse::failure(
                        'Paymos returned a refund response for a different project.',
                        $refundId,
                        [],
                        'project_mismatch'
                    );
                }
            }

            if (array_key_exists('invoice_id', $refund)) {
                $refundInvoiceId = is_string($refund['invoice_id']) ? trim($refund['invoice_id']) : '';
                if ($refundInvoiceId === '' || $refundInvoiceId !== $invoiceId) {
                    Craft::error(sprintf('Paymos refund create response for %s has mismatched invoice_id.', $invoiceId), self::LOG_CATEGORY);

                    return PaymosResponse::failure(
                        'Paymos returned a refund response for a different invoice.',
                        $refundId,
                        [],
                        'invoice_mismatch'
                    );
                }
            }

            $status = strtolower(trim((string) ($refund['status'] ?? 'created')));
            if ($status === 'completed') {
                return PaymosResponse::success($refundId, $refund, 'Paymos refund completed.');
            }
            if ($status === 'failed' || $status === 'cancelled') {
                return PaymosResponse::failure("Paymos refund {$status}.", $refundId, $refund, $status);
            }

            return PaymosResponse::processing($refundId, $refund, "Paymos refund initiated ({$status}).");
        } catch (ApiException $e) {
            Craft::error(sprintf('Paymos API error during refund (%d %s) for %s: %s', $e->statusCode(), $e->errorCode(), $invoiceId, $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to initiate Paymos refund right now. Please check the logs for details.',
                $invoiceId,
                [],
                $e->errorCode() !== '' ? $e->errorCode() : (string) $e->statusCode()
            );
        } catch (\Throwable $e) {
            Craft::error(sprintf('Unexpected error during Paymos refund for %s: %s', $invoiceId, $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return PaymosResponse::failure(
                'Unable to initiate Paymos refund right now. Please check the logs for details.',
                $invoiceId,
                [],
                'gateway_error'
            );
        }
    }

    public function processWebHook(): WebResponse
    {
        $response = Craft::$app->getResponse();
        $response->format = WebResponse::FORMAT_JSON;
        $headers = $response->getHeaders();
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'no-store');

        $request = Craft::$app->getRequest();
        $rawBody = (string) $request->getRawBody();
        if (strlen($rawBody) > self::MAX_WEBHOOK_BODY_BYTES) {
            return $this->webhookProblemResponse(
                $response,
                413,
                'payload_too_large',
                'Webhook payload exceeds the 1 MiB limit.'
            );
        }

        $secret = trim((string) $this->getWebhookSecret());
        if ($secret === '') {
            Craft::error('Paymos webhook secret is not configured.', self::LOG_CATEGORY);

            return $this->webhookProblemResponse(
                $response,
                500,
                'webhook_not_configured',
                'Webhook secret is not configured.'
            );
        }

        $signature = trim((string) $request->getHeaders()->get('X-Webhook-Signature', ''));
        if ($signature === '') {
            return $this->webhookProblemResponse(
                $response,
                401,
                'missing_webhook_signature',
                'Missing Paymos webhook signature.'
            );
        }

        $eventStore = $this->createEventStore();
        try {
            $verifier = new WebhookVerifier($secret, 300);
            $processor = new WebhookEventProcessor($verifier, $eventStore, CraftEventStore::DEFAULT_TTL_SECONDS);
            $now = $this->nowTimestamp();

            try {
                $decoded = $verifier->decodeVerifiedPayload($signature, $rawBody, $now);
            } catch (SignatureMismatchException|TimestampSkewException) {
                return $this->webhookProblemResponse(
                    $response,
                    401,
                    'invalid_webhook_signature',
                    'Invalid Paymos webhook signature or timestamp.'
                );
            } catch (\JsonException|\RuntimeException) {
                return $this->webhookProblemResponse(
                    $response,
                    400,
                    'invalid_webhook_payload',
                    'Invalid Paymos webhook payload.'
                );
            }

            if (array_is_list($decoded) || !isset($decoded['data']) || !is_array($decoded['data']) || ($decoded['data'] !== [] && array_is_list($decoded['data']))) {
                return $this->webhookProblemResponse(
                    $response,
                    400,
                    'invalid_webhook_payload',
                    'Invalid Paymos webhook JSON object.'
                );
            }

            if (!self::isWebhookSecretCompatibleWithApiKey($secret, trim((string) $this->getApiKey()))) {
                Craft::error('Paymos webhook secret environment prefix does not match configured API key.', self::LOG_CATEGORY);

                return $this->webhookProblemResponse(
                    $response,
                    500,
                    'webhook_environment_mismatch',
                    'Webhook secret environment does not match configured API key.'
                );
            }

            $event = $processor->process($signature, $rawBody, $now);

            $eventId = trim((string) $event['event_id']);
            $eventType = strtolower(trim((string) $event['event_type']));
            $data = $event['data'];

            if (str_starts_with($eventType, 'invoice.')) {
                return $this->handleInvoiceWebhook($response, $eventStore, $event, $eventId, $eventType, $data);
            }

            if (str_starts_with($eventType, 'withdrawal.')) {
                return $this->handleWithdrawalWebhook($response, $eventStore, $event, $eventId, $eventType, $data);
            }

            Craft::info(sprintf('Ignoring non-order Paymos webhook event %s (%s).', $eventType, $eventId), self::LOG_CATEGORY);
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'ignored'];

            return $response;
        } catch (DuplicateEventException) {
            $response->statusCode = 200;
            $response->data = ['received' => true, 'duplicate' => true];

            return $response;
        } catch (EventInProgressException) {
            return $this->webhookProblemResponse(
                $response,
                409,
                'webhook_event_in_progress',
                'Webhook event is already being processed by another delivery.'
            );
        } catch (SignatureMismatchException|TimestampSkewException) {
            return $this->webhookProblemResponse(
                $response,
                401,
                'invalid_webhook_signature',
                'Invalid Paymos webhook signature or timestamp.'
            );
        } catch (\Throwable $e) {
            Craft::error(sprintf('Unexpected error processing Paymos webhook: %s', $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return $this->webhookProblemResponse(
                $response,
                500,
                'internal_error',
                'Internal error processing Paymos webhook.'
            );
        } finally {
            $eventStore->releaseAll();
        }
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $data
     */
    private function handleInvoiceWebhook(
        WebResponse $response,
        CraftEventStore $eventStore,
        array $event,
        string $eventId,
        string $eventType,
        array $data
    ): WebResponse {
        $invoiceId = is_string($data['invoice_id'] ?? null) ? trim($data['invoice_id']) : '';
        $externalOrderId = is_array($data['order'] ?? null) && is_string($data['order']['external_id'] ?? null)
            ? trim($data['order']['external_id'])
            : '';

        if ($invoiceId === '' && $externalOrderId === '') {
            return $this->webhookProblemResponse(
                $response,
                400,
                'invalid_webhook_payload',
                'Missing invoice_id and order.external_id in invoice webhook.'
            );
        }

        $transactionsService = CommercePlugin::getInstance()->getTransactions();
        $transaction = $externalOrderId !== '' ? $transactionsService->getTransactionByHash($externalOrderId) : null;
        if ($transaction === null && $invoiceId !== '') {
            $transaction = $transactionsService->getTransactionByReference($invoiceId);
        }

        if ($transaction === null) {
            $configuredProjectId = trim((string) $this->getProjectId());
            $webhookProjectId = is_string($data['project_id'] ?? null) ? trim($data['project_id']) : '';
            $isForeignProject = $configuredProjectId !== ''
                && $webhookProjectId !== ''
                && $webhookProjectId !== $configuredProjectId;

            if ($isForeignProject || !self::isPotentialCraftTransactionHash($externalOrderId)) {
                Craft::info(
                    sprintf(
                        'Ignoring foreign Paymos invoice webhook %s (%s); no local Craft Commerce transaction matched.',
                        $eventId,
                        $invoiceId !== '' ? $invoiceId : $externalOrderId
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'outcome' => 'ignored_foreign_invoice'];

                return $response;
            }

            // 409 asks Paymos to retry in case the webhook raced Craft's redirect transaction commit.
            return $this->webhookProblemResponse(
                $response,
                409,
                'transaction_not_found',
                'Matching Craft Commerce transaction was not found yet; please retry.'
            );
        }

        if (!$this->isOwnedTransaction($transaction)) {
            Craft::warning(
                sprintf('Rejected Paymos invoice webhook %s: transaction %s belongs to another gateway.', $eventId, (string) $transaction->hash),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                403,
                'gateway_mismatch',
                'Transaction does not belong to this gateway.'
            );
        }

        if ($transaction->type !== TransactionRecord::TYPE_PURCHASE) {
            Craft::warning(
                sprintf('Ignoring Paymos invoice webhook %s for non-purchase transaction %s.', $eventId, (string) $transaction->hash),
                self::LOG_CATEGORY
            );
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'ignored'];

            return $response;
        }

        $action = StatusMapper::invoiceAction($eventType, is_string($data['status'] ?? null) ? $data['status'] : null);

        if (in_array($action, [
            StatusMapper::ACTION_IGNORE,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_CONFIRMING,
        ], true)) {
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'pending'];

            return $response;
        }

        // Defense-in-depth idempotency even if cache was cleared: never duplicate settlement
        // and never append failure to an already-settled transaction.
        if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE && $transactionsService->isTransactionSuccessful($transaction)) {
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'status' => 'already_settled'];

            return $response;
        }

        // Reverse-verify against live Paymos GET /v1/invoices/{id}.
        $config = $this->createClientConfig();
        $client = $this->createClientFromConfig($config);
        $txDecimals = $this->resolveCurrencyDecimals((string) $transaction->paymentCurrency);
        $expected = [
            'project_id' => trim((string) $this->getProjectId()),
            'external_order_id' => (string) $transaction->hash,
            'amount' => PaymosMapper::formatDecimalAmount($transaction->paymentAmount, $txDecimals),
            'currency' => (string) $transaction->paymentCurrency,
            'environment' => $config->isSandbox() ? 'sandbox' : 'live',
        ];
        if (trim((string) $transaction->reference) !== '') {
            $expected['invoice_id'] = trim((string) $transaction->reference);
        }

        try {
            $verification = (new InvoiceReverseVerifier($client))->verify(new WebhookEvent($event), $expected);
        } catch (ApiException $e) {
            if (self::isNonTransientClientError($e)) {
                Craft::warning(
                    sprintf(
                        'Paymos invoice webhook %s reverse-verification failed permanently (HTTP %d %s) for invoice %s; manual merchant review required.',
                        $eventId,
                        $e->statusCode(),
                        $e->errorCode(),
                        $invoiceId
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = [
                    'received' => true,
                    'outcome' => 'manual_review',
                    'status' => 'reverse_verification_4xx_manual_review',
                ];

                return $response;
            }

            Craft::error(
                sprintf(
                    'Paymos invoice webhook %s reverse-verification temporarily failed (HTTP %d %s) for invoice %s: %s',
                    $eventId,
                    $e->statusCode(),
                    $e->errorCode(),
                    $invoiceId,
                    $this->redactForLog($e->getMessage())
                ),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                503,
                'reverse_verification_unavailable',
                'Paymos verification is temporarily unavailable; please retry.'
            );
        }

        if (!$verification->isVerified()) {
            $reason = $verification->reason();
            Craft::error(
                sprintf('Paymos invoice webhook %s reverse-verification failed (%s) for invoice %s.', $eventId, $reason, $invoiceId),
                self::LOG_CATEGORY
            );

            if ($reason === 'amount_mismatch' || $reason === 'currency_mismatch') {
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'amount_mismatch_manual_review'];

                return $response;
            }

            if (in_array($reason, ['environment_mismatch', 'project_mismatch', 'invoice_mismatch', 'external_order_mismatch'], true)) {
                Craft::warning(
                    sprintf(
                        'Paymos invoice webhook %s reverse-verification permanent mismatch (%s) for invoice %s; manual merchant review required.',
                        $eventId,
                        $reason,
                        $invoiceId
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = [
                    'received' => true,
                    'outcome' => 'manual_review',
                    'status' => $reason . '_manual_review',
                ];

                return $response;
            }

            $problem = self::mapReverseVerificationProblem($reason);

            return $this->webhookProblemResponse(
                $response,
                409,
                $problem['code'],
                $problem['detail']
            );
        }

        $verifiedInvoice = $verification->invoice();

        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            Craft::warning(
                sprintf('Paymos invoice %s for transaction %s was paid late after closing; manual merchant review required.', $invoiceId, (string) $transaction->hash),
                self::LOG_CATEGORY
            );
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'paid_late_noted'];

            return $response;
        }

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $order = $transaction->getOrder();
            $isFailedTx = $transaction->status === TransactionRecord::STATUS_FAILED
                || $this->hasExistingFailedChild($transaction, '');
            $isCancelledOrder = $order !== null && $order->dateCancelled !== null;

            if ($isFailedTx || $isCancelledOrder) {
                $reason = $isCancelledOrder ? 'cancelled_order' : 'failed_transaction';
                Craft::warning(
                    sprintf(
                        'Blocked Paymos settlement for invoice %s (transaction %s) because local state is %s; manual merchant review required.',
                        $invoiceId,
                        (string) $transaction->hash,
                        $reason
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = [
                    'received' => true,
                    'outcome' => 'manual_review',
                    'status' => $isCancelledOrder ? 'order_cancelled_manual_review' : 'transaction_failed_manual_review',
                ];

                return $response;
            }

            $amountMismatch = $this->verifyLiveOrderAmount($transaction, $verifiedInvoice, $data);
            if ($amountMismatch !== null) {
                Craft::error($amountMismatch, self::LOG_CATEGORY);
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'amount_mismatch_manual_review'];

                return $response;
            }

            $child = $transactionsService->createTransaction(null, $transaction);
            $child->status = TransactionRecord::STATUS_SUCCESS;
            $child->reference = $invoiceId !== '' ? $invoiceId : $transaction->reference;
            $child->code = $eventType;
            $child->message = 'Confirmed via Paymos webhook.';
            $child->response = $event;

            if (!$transactionsService->saveTransaction($child)) {
                Craft::error(
                    sprintf('Failed to save Paymos settled child transaction for invoice %s (%s).', $invoiceId, $eventId),
                    self::LOG_CATEGORY
                );

                return $this->webhookProblemResponse(
                    $response,
                    500,
                    'transaction_persistence_failed',
                    'Failed to persist Craft Commerce transaction.'
                );
            }

            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'success'];

            return $response;
        }

        if ($action === StatusMapper::ACTION_FAIL_ORDER || $action === StatusMapper::ACTION_CANCEL_ORDER) {
            $resolvedRef = $invoiceId !== '' ? $invoiceId : (string) $transaction->reference;
            $order = $transaction->getOrder();
            $isCancelledOrder = $order !== null && $order->dateCancelled !== null;
            if (
                $transaction->status === TransactionRecord::STATUS_FAILED
                || $this->hasExistingFailedChild($transaction, $resolvedRef)
                || $this->hasExistingFailedChild($transaction, '')
                || $isCancelledOrder
            ) {
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = [
                    'received' => true,
                    'status' => $isCancelledOrder ? 'order_cancelled' : 'already_failed',
                ];

                return $response;
            }

            $child = $transactionsService->createTransaction(null, $transaction);
            $child->status = TransactionRecord::STATUS_FAILED;
            $child->reference = $resolvedRef;
            $child->code = $eventType;
            $child->message = "Paymos webhook reported {$eventType}.";
            $child->response = $event;

            if (!$transactionsService->saveTransaction($child)) {
                Craft::error(
                    sprintf('Failed to save Paymos failed child transaction for invoice %s (%s).', $invoiceId, $eventId),
                    self::LOG_CATEGORY
                );

                return $this->webhookProblemResponse(
                    $response,
                    500,
                    'transaction_persistence_failed',
                    'Failed to persist Craft Commerce transaction.'
                );
            }

            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'failed'];

            return $response;
        }

        $eventStore->commit($eventId);
        $response->statusCode = 200;
        $response->data = ['received' => true, 'outcome' => 'ignored'];

        return $response;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $data
     */
    private function handleWithdrawalWebhook(
        WebResponse $response,
        CraftEventStore $eventStore,
        array $event,
        string $eventId,
        string $eventType,
        array $data
    ): WebResponse {
        $withdrawalType = strtolower(trim((string) ($data['type'] ?? '')));
        if ($withdrawalType !== 'refund') {
            Craft::info(
                sprintf('Ignoring non-refund Paymos withdrawal webhook %s (%s).', $eventType, $eventId),
                self::LOG_CATEGORY
            );
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'ignored'];

            return $response;
        }

        $withdrawalId = is_string($data['withdrawal_id'] ?? null) ? trim($data['withdrawal_id']) : '';
        $invoiceId = is_string($data['invoice_id'] ?? null) ? trim($data['invoice_id']) : '';
        $refundExternalOrderId = is_string($data['external_order_id'] ?? null) ? trim($data['external_order_id']) : '';

        if ($withdrawalId === '') {
            return $this->webhookProblemResponse(
                $response,
                400,
                'invalid_webhook_payload',
                'Missing withdrawal_id in refund webhook.'
            );
        }

        $transactionsService = CommercePlugin::getInstance()->getTransactions();
        $refundTx = $this->findRefundTransaction($transactionsService, $withdrawalId, $refundExternalOrderId, $invoiceId);
        if ($refundTx === null) {
            $localPurchaseTx = $invoiceId !== '' ? $transactionsService->getTransactionByReference($invoiceId) : null;
            $ownsLocalInvoice = $localPurchaseTx !== null
                && $localPurchaseTx->type === TransactionRecord::TYPE_PURCHASE
                && $this->isOwnedTransaction($localPurchaseTx);
            $isCraftRefundKey = $refundExternalOrderId !== ''
                && str_starts_with($refundExternalOrderId, 'craft_refund_');

            if (!$ownsLocalInvoice && !$isCraftRefundKey) {
                Craft::info(
                    sprintf(
                        'Ignoring foreign Paymos refund webhook %s (%s); no local Craft Commerce invoice or craft_refund_ reference matched.',
                        $eventId,
                        $withdrawalId
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'outcome' => 'ignored_foreign_refund'];

                return $response;
            }

            // Genuine Craft refund commit race (craft_refund_* key, non-overpayment) -> retryable 409.
            $webhookMode = strtolower(trim((string) ($data['mode'] ?? '')));
            if ($isCraftRefundKey && $webhookMode !== 'overpayment') {
                return $this->webhookProblemResponse(
                    $response,
                    409,
                    'transaction_not_found',
                    'Matching Craft Commerce refund transaction was not found yet; please retry.'
                );
            }

            // Dashboard/API-initiated refunds (both overpayment and non-craft_refund_ full refunds)
            // have no Craft TYPE_REFUND child; reverse-verify and acknowledge with HTTP 200 + dedup
            // commit so Craft avoids 16-hour retry storms.
            $config = $this->createClientConfig();
            $client = $this->createClientFromConfig($config);
            try {
                $liveRefund = $client->refunds()->get($withdrawalId);
                $resolvedInvoiceId = is_string($liveRefund['invoice_id'] ?? null) && trim($liveRefund['invoice_id']) !== ''
                    ? trim($liveRefund['invoice_id'])
                    : $invoiceId;
                $liveInvoice = $resolvedInvoiceId !== '' ? $client->invoices()->get($resolvedInvoiceId) : null;
            } catch (ApiException $e) {
                if (self::isNonTransientClientError($e)) {
                    Craft::warning(
                        sprintf(
                            'Paymos external refund webhook %s reverse-verification failed permanently (HTTP %d %s) for withdrawal %s; manual merchant review required.',
                            $eventId,
                            $e->statusCode(),
                            $e->errorCode(),
                            $withdrawalId
                        ),
                        self::LOG_CATEGORY
                    );
                    $eventStore->commit($eventId);
                    $response->statusCode = 200;
                    $response->data = [
                        'received' => true,
                        'outcome' => 'manual_review',
                        'status' => 'reverse_verification_4xx_manual_review',
                    ];

                    return $response;
                }

                Craft::error(
                    sprintf(
                        'Paymos external refund webhook %s reverse-verification temporarily failed (HTTP %d %s) for withdrawal %s: %s',
                        $eventId,
                        $e->statusCode(),
                        $e->errorCode(),
                        $withdrawalId,
                        $this->redactForLog($e->getMessage())
                    ),
                    self::LOG_CATEGORY
                );

                return $this->webhookProblemResponse(
                    $response,
                    503,
                    'reverse_verification_unavailable',
                    'Paymos verification is temporarily unavailable; please retry.'
                );
            }

            if ($liveInvoice !== null) {
                try {
                    $verifiedExternal = VerifiedRefund::fromApi($liveRefund, $liveInvoice, new \DateTimeImmutable('now'));
                    $expectedEnvironment = $config->isSandbox() ? 'sandbox' : 'live';
                    $matchesGateway = $verifiedExternal->withdrawalId() === $withdrawalId
                        && $verifiedExternal->projectId() === trim((string) $this->getProjectId())
                        && $verifiedExternal->environment() === $expectedEnvironment
                        && ($localPurchaseTx === null || trim((string) $localPurchaseTx->reference) === '' || $verifiedExternal->invoiceId() === trim((string) $localPurchaseTx->reference));

                    if ($matchesGateway) {
                        if ($verifiedExternal->mode() !== 'full') {
                            Craft::info(
                                sprintf('Ignoring %s Paymos refund webhook %s (%s); Craft order remains paid.', $verifiedExternal->mode(), $eventId, $withdrawalId),
                                self::LOG_CATEGORY
                            );
                            $eventStore->commit($eventId);
                            $response->statusCode = 200;
                            $response->data = ['received' => true, 'outcome' => 'ignored_overpayment_refund'];

                            return $response;
                        }

                        Craft::warning(
                            sprintf(
                                'Observed external Dashboard/API full Paymos refund %s (%s) for invoice %s; manual merchant review required.',
                                $eventId,
                                $withdrawalId,
                                $verifiedExternal->invoiceId()
                            ),
                            self::LOG_CATEGORY
                        );
                        $eventStore->commit($eventId);
                        $response->statusCode = 200;
                        $response->data = ['received' => true, 'outcome' => 'observed_external_refund'];

                        return $response;
                    }
                } catch (\UnexpectedValueException $e) {
                    Craft::warning(
                        sprintf('Paymos external refund evidence invalid for %s (%s); manual merchant review required: %s', $withdrawalId, $eventId, $this->redactForLog($e->getMessage())),
                        self::LOG_CATEGORY
                    );
                }
            }

            Craft::warning(
                sprintf('External Paymos refund webhook %s (%s) could not be verified cleanly; manual merchant review required.', $eventId, $withdrawalId),
                self::LOG_CATEGORY
            );
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = [
                'received' => true,
                'outcome' => 'manual_review',
                'status' => 'external_refund_manual_review',
            ];

            return $response;
        }

        if (!$this->isOwnedTransaction($refundTx)) {
            Craft::warning(
                sprintf('Rejected Paymos refund webhook %s: refund transaction belongs to another gateway.', $eventId),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                403,
                'gateway_mismatch',
                'Transaction does not belong to this gateway.'
            );
        }

        $refundTxRef = trim((string) $refundTx->reference);
        if ($refundTxRef !== '' && $refundTxRef !== $withdrawalId) {
            Craft::warning(
                sprintf('Rejected Paymos refund webhook %s: withdrawal_id %s does not match transaction reference %s.', $eventId, $withdrawalId, $refundTxRef),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                409,
                'withdrawal_reference_mismatch',
                'Webhook withdrawal_id does not match the refund transaction reference.'
            );
        }

        $purchaseTx = $refundTx->getParent();
        if ($purchaseTx !== null && !$this->isOwnedTransaction($purchaseTx)) {
            Craft::warning(
                sprintf('Rejected Paymos refund webhook %s: parent purchase transaction belongs to another gateway.', $eventId),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                403,
                'gateway_mismatch',
                'Parent transaction does not belong to this gateway.'
            );
        }

        $isRewound = ($eventType === 'withdrawal.completion_rewound');
        $withdrawalAction = StatusMapper::withdrawalAction($eventType, is_string($data['status'] ?? null) ? $data['status'] : null);

        if (!$isRewound && in_array($withdrawalAction, [StatusMapper::ACTION_IGNORE, StatusMapper::ACTION_PROCESSING], true)) {
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => $withdrawalAction];

            return $response;
        }

        // Reverse-verify via GET /v1/refunds/{id} AND GET /v1/invoices/{invoice_id}.
        $config = $this->createClientConfig();
        $client = $this->createClientFromConfig($config);

        try {
            $liveRefund = $client->refunds()->get($withdrawalId);
            $resolvedInvoiceId = is_string($liveRefund['invoice_id'] ?? null) && trim($liveRefund['invoice_id']) !== ''
                ? trim($liveRefund['invoice_id'])
                : $invoiceId;
            if ($resolvedInvoiceId === '') {
                Craft::error(sprintf('Paymos refund reverse-verification for %s missing invoice_id.', $withdrawalId), self::LOG_CATEGORY);

                return $this->webhookProblemResponse(
                    $response,
                    409,
                    'missing_invoice_id',
                    'Live refund record is missing an invoice_id for verification.'
                );
            }

            $liveInvoice = $client->invoices()->get($resolvedInvoiceId);
        } catch (ApiException $e) {
            if (self::isNonTransientClientError($e)) {
                Craft::warning(
                    sprintf(
                        'Paymos refund webhook %s reverse-verification failed permanently (HTTP %d %s) for withdrawal %s; manual merchant review required.',
                        $eventId,
                        $e->statusCode(),
                        $e->errorCode(),
                        $withdrawalId
                    ),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = [
                    'received' => true,
                    'outcome' => 'manual_review',
                    'status' => 'reverse_verification_4xx_manual_review',
                ];

                return $response;
            }

            Craft::error(
                sprintf(
                    'Paymos refund webhook %s reverse-verification temporarily failed (HTTP %d %s) for withdrawal %s: %s',
                    $eventId,
                    $e->statusCode(),
                    $e->errorCode(),
                    $withdrawalId,
                    $this->redactForLog($e->getMessage())
                ),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                503,
                'reverse_verification_unavailable',
                'Paymos verification is temporarily unavailable; please retry.'
            );
        }

        try {
            $verifiedRefund = VerifiedRefund::fromApi($liveRefund, $liveInvoice, new \DateTimeImmutable('now'));
        } catch (\UnexpectedValueException $e) {
            Craft::error(sprintf('Paymos refund evidence invalid for %s: %s', $withdrawalId, $this->redactForLog($e->getMessage())), self::LOG_CATEGORY);

            return $this->webhookProblemResponse(
                $response,
                409,
                'refund_evidence_invalid',
                'Live Paymos refund evidence could not be verified.'
            );
        }

        $expectedEnvironment = $config->isSandbox() ? 'sandbox' : 'live';
        if (
            $verifiedRefund->withdrawalId() !== $withdrawalId
            || $verifiedRefund->projectId() !== trim((string) $this->getProjectId())
            || $verifiedRefund->environment() !== $expectedEnvironment
            || ($purchaseTx !== null && trim((string) $purchaseTx->reference) !== '' && $verifiedRefund->invoiceId() !== trim((string) $purchaseTx->reference))
        ) {
            Craft::error(
                sprintf('Paymos refund reverse-verification binding mismatch for %s (%s).', $withdrawalId, $eventId),
                self::LOG_CATEGORY
            );

            return $this->webhookProblemResponse(
                $response,
                409,
                'refund_binding_mismatch',
                'Live Paymos refund does not match this gateway or original invoice.'
            );
        }

        if ($verifiedRefund->mode() !== 'full') {
            Craft::info(
                sprintf('Ignoring %s Paymos refund webhook %s (%s); Craft order remains paid.', $verifiedRefund->mode(), $eventId, $withdrawalId),
                self::LOG_CATEGORY
            );
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'ignored_overpayment_refund'];

            return $response;
        }

        $liveStatus = strtolower(trim($verifiedRefund->status()));
        if ($withdrawalAction === StatusMapper::ACTION_COMPLETED && $liveStatus !== 'completed') {
            return $this->webhookProblemResponse(
                $response,
                409,
                'status_mismatch',
                'Live Paymos refund status does not match the webhook event.'
            );
        }
        if ($withdrawalAction === StatusMapper::ACTION_FAILED && $liveStatus !== 'failed') {
            return $this->webhookProblemResponse(
                $response,
                409,
                'status_mismatch',
                'Live Paymos refund status does not match the webhook event.'
            );
        }
        if ($withdrawalAction === StatusMapper::ACTION_CANCELLED && $liveStatus !== 'cancelled') {
            return $this->webhookProblemResponse(
                $response,
                409,
                'status_mismatch',
                'Live Paymos refund status does not match the webhook event.'
            );
        }
        if ($isRewound && $liveStatus === 'completed') {
            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'already_recompleted'];

            return $response;
        }

        // Attach finalized TYPE_REFUND directly under the parent purchase transaction so
        // Craft Commerce's refundableAmountForTransaction() and Order::getTotalPaid() update accurately.
        $parentForFinal = $purchaseTx ?? $refundTx;
        $existingChildren = $parentForFinal->id !== null
            ? $transactionsService->getChildrenByTransactionId((int) $parentForFinal->id)
            : [];

        $hasSuccessRefund = ($refundTx->status === TransactionRecord::STATUS_SUCCESS);
        $hasFailedForEvent = false;
        foreach ($existingChildren as $child) {
            if ($child->type !== TransactionRecord::TYPE_REFUND) {
                continue;
            }
            if ($child->status === TransactionRecord::STATUS_SUCCESS) {
                $hasSuccessRefund = true;
            }
            if (
                $child->status === TransactionRecord::STATUS_FAILED
                && trim((string) $child->reference) === $withdrawalId
                && $child->code === $eventType
            ) {
                $hasFailedForEvent = true;
            }
        }

        if ($withdrawalAction === StatusMapper::ACTION_COMPLETED) {
            if ($hasSuccessRefund) {
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'already_refunded'];

                return $response;
            }

            $finalRefund = $transactionsService->createTransaction(null, $parentForFinal, TransactionRecord::TYPE_REFUND);
            $finalRefund->amount = $refundTx->amount;
            $finalRefund->paymentAmount = $refundTx->paymentAmount;
            $finalRefund->currency = $refundTx->currency;
            $finalRefund->paymentCurrency = $refundTx->paymentCurrency;
            $finalRefund->paymentRate = $refundTx->paymentRate;
            $finalRefund->status = TransactionRecord::STATUS_SUCCESS;
            $finalRefund->reference = $withdrawalId;
            $finalRefund->code = $eventType;
            $finalRefund->message = 'Paymos refund completed.';
            $finalRefund->response = $event;

            if (!$transactionsService->saveTransaction($finalRefund)) {
                Craft::error(
                    sprintf('Failed to save finalized Paymos refund transaction for %s (%s).', $withdrawalId, $eventId),
                    self::LOG_CATEGORY
                );

                return $this->webhookProblemResponse(
                    $response,
                    500,
                    'transaction_persistence_failed',
                    'Failed to persist Craft Commerce refund transaction.'
                );
            }

            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'refund_completed'];

            return $response;
        }

        if ($isRewound || $withdrawalAction === StatusMapper::ACTION_FAILED || $withdrawalAction === StatusMapper::ACTION_CANCELLED) {
            if (!$isRewound && $hasSuccessRefund) {
                Craft::warning(
                    sprintf('Ignoring stale refund event %s for already-completed refund %s.', $eventType, $withdrawalId),
                    self::LOG_CATEGORY
                );
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'already_refunded'];

                return $response;
            }

            if ($hasFailedForEvent) {
                $eventStore->commit($eventId);
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'already_failed'];

                return $response;
            }

            if ($isRewound) {
                Craft::error(
                    sprintf('Paymos refund %s completion was rewound (live status: %s); manual review required.', $withdrawalId, $liveStatus),
                    self::LOG_CATEGORY
                );
            }

            $finalRefund = $transactionsService->createTransaction(null, $parentForFinal, TransactionRecord::TYPE_REFUND);
            $finalRefund->amount = $refundTx->amount;
            $finalRefund->paymentAmount = $refundTx->paymentAmount;
            $finalRefund->currency = $refundTx->currency;
            $finalRefund->paymentCurrency = $refundTx->paymentCurrency;
            $finalRefund->paymentRate = $refundTx->paymentRate;
            $finalRefund->status = TransactionRecord::STATUS_FAILED;
            $finalRefund->reference = $withdrawalId;
            $finalRefund->code = $eventType;
            $finalRefund->message = $isRewound
                ? "Paymos refund completion rewound (current status: {$liveStatus}); manual review required."
                : "Paymos refund {$liveStatus}.";
            $finalRefund->response = $event;

            if (!$transactionsService->saveTransaction($finalRefund)) {
                Craft::error(
                    sprintf('Failed to save failed Paymos refund transaction for %s (%s).', $withdrawalId, $eventId),
                    self::LOG_CATEGORY
                );

                return $this->webhookProblemResponse(
                    $response,
                    500,
                    'transaction_persistence_failed',
                    'Failed to persist Craft Commerce refund transaction.'
                );
            }

            $eventStore->commit($eventId);
            $response->statusCode = 200;
            $response->data = ['received' => true, 'outcome' => 'refund_failed'];

            return $response;
        }

        $eventStore->commit($eventId);
        $response->statusCode = 200;
        $response->data = ['received' => true, 'outcome' => 'ignored'];

        return $response;
    }

    /**
     * Cancel any prior unpaid Paymos redirect invoice on this order before issuing a replacement.
     */
    private function closePriorOpenInvoices(Order $order, Transaction $currentTransaction, Client $client): ?PaymosResponse
    {
        if ($order->id === null) {
            return null;
        }

        $transactionsService = CommercePlugin::getInstance()->getTransactions();
        $existingTransactions = $transactionsService->getAllTransactionsByOrderId((int) $order->id);
        $replacement = new InvoiceReplacement($client);

        foreach ($existingTransactions as $prior) {
            if (!$this->isOwnedTransaction($prior)) {
                continue;
            }
            if ($prior->type !== TransactionRecord::TYPE_PURCHASE || $prior->status !== TransactionRecord::STATUS_REDIRECT) {
                continue;
            }
            if ($prior->hash === $currentTransaction->hash) {
                continue;
            }
            $priorInvoiceId = trim((string) $prior->reference);
            if ($priorInvoiceId === '') {
                continue;
            }
            if ($transactionsService->isTransactionSuccessful($prior) || $this->hasExistingFailedChild($prior, $priorInvoiceId)) {
                continue;
            }

            $result = $replacement->close($priorInvoiceId, '', 'superseded_by_new_checkout');
            if (!$result->isClosed()) {
                Craft::warning($result->summary(), self::LOG_CATEGORY);
                $buyerMessage = $result->reason() === InvoiceReplacementResult::REASON_PAID
                    ? 'A previous payment for this order has already been completed. Please check your order or contact support.'
                    : 'A previous Paymos payment session for this order is still active. Please complete it or wait for it to expire before starting a new payment.';

                return PaymosResponse::failure(
                    $buyerMessage,
                    $priorInvoiceId,
                    [],
                    'previous_invoice_' . $result->reason()
                );
            }

            if ($prior->id !== null) {
                $superseded = $transactionsService->createTransaction(null, $prior);
                $superseded->status = TransactionRecord::STATUS_FAILED;
                $superseded->reference = $priorInvoiceId;
                $superseded->code = 'superseded_by_new_checkout';
                $superseded->message = 'Closed prior Paymos invoice before issuing replacement.';
                $transactionsService->saveTransaction($superseded);
            }
        }

        return null;
    }

    /**
     * Verify 3-way AmountGuard against BOTH the transaction snapshot AND the LIVE Craft order
     * (prevents cart-mutation bypass where items are added after invoice creation).
     *
     * Returns null when safe, or a detailed diagnostic summary string when unsafe.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed>|null $eventData
     */
    private function verifyLiveOrderAmount(Transaction $transaction, array $invoice, ?array $eventData): ?string
    {
        $order = $transaction->getOrder();
        if ($order === null) {
            return sprintf('Paymos payment received for transaction %s, but no Craft Commerce order was found; manual review required.', (string) $transaction->hash);
        }

        $txCurrency = strtoupper(trim((string) $transaction->paymentCurrency));
        $txDecimals = $this->resolveCurrencyDecimals($txCurrency);
        $txAmount = PaymosMapper::formatDecimalAmount($transaction->paymentAmount, $txDecimals);

        $liveCurrency = strtoupper(trim((string) ($order->paymentCurrency ?: $order->currency)));
        $liveDecimals = $this->resolveCurrencyDecimals($liveCurrency !== '' ? $liveCurrency : $txCurrency);

        $orderCurrency = strtoupper(trim((string) $order->currency));
        if ($orderCurrency === $liveCurrency) {
            $liveRaw = method_exists($order, 'getOutstandingBalance')
                ? $order->getOutstandingBalance()
                : $order->getTotalPrice();
        } else {
            $liveRaw = method_exists($order, 'getPaymentAmount')
                ? $order->getPaymentAmount()
                : $transaction->paymentAmount;
        }

        $liveAmount = null;
        if (is_numeric($liveRaw) && (float) $liveRaw > 0.0) {
            try {
                $liveAmount = PaymosMapper::formatDecimalAmount($liveRaw, $liveDecimals);
            } catch (\InvalidArgumentException) {
                $liveAmount = null;
            }
        }

        $safe = $liveAmount !== null && PaymosMapper::isInvoiceSafeForTransaction(
            $invoice,
            $txAmount,
            $txCurrency,
            $liveAmount,
            $liveCurrency,
            $eventData
        );

        if ($safe) {
            return null;
        }

        $invoiceOrder = is_array($invoice['order'] ?? null) ? $invoice['order'] : [];
        $eventOrder = is_array($eventData['order'] ?? null) ? $eventData['order'] : $invoiceOrder;

        return AmountGuard::mismatchSummary(
            (string) ($invoiceOrder['amount'] ?? ''),
            (string) ($invoiceOrder['currency'] ?? ''),
            $liveAmount ?? (is_scalar($liveRaw) ? (string) $liveRaw : 'n/a'),
            $liveCurrency,
            (string) ($eventOrder['amount'] ?? ''),
            (string) ($eventOrder['currency'] ?? '')
        );
    }

    private function findRefundTransaction(
        object $transactionsService,
        string $withdrawalId,
        string $refundExternalOrderId,
        string $invoiceId
    ): ?Transaction {
        $byRef = $transactionsService->getTransactionByReference($withdrawalId);
        if ($byRef !== null && $byRef->type === TransactionRecord::TYPE_REFUND) {
            return $byRef;
        }

        if ($refundExternalOrderId !== '') {
            $parentHash = PaymosMapper::parseParentHashFromRefundExternalOrderId($refundExternalOrderId);
            if ($parentHash !== null) {
                $parentTx = $transactionsService->getTransactionByHash($parentHash);
                if ($parentTx !== null && $parentTx->id !== null) {
                    $matched = $this->findRefundChildOnTransaction($transactionsService, $parentTx, $withdrawalId);
                    if ($matched !== null) {
                        return $matched;
                    }
                }
            }
        }

        if ($invoiceId !== '') {
            $purchaseTx = $transactionsService->getTransactionByReference($invoiceId);
            if ($purchaseTx !== null && $purchaseTx->id !== null) {
                $matched = $this->findRefundChildOnTransaction($transactionsService, $purchaseTx, $withdrawalId);
                if ($matched !== null) {
                    return $matched;
                }
                foreach ($transactionsService->getChildrenByTransactionId((int) $purchaseTx->id) as $child) {
                    if ($child->id !== null && $child->type === TransactionRecord::TYPE_PURCHASE) {
                        $nested = $this->findRefundChildOnTransaction($transactionsService, $child, $withdrawalId);
                        if ($nested !== null) {
                            return $nested;
                        }
                    }
                }
            }
        }

        return null;
    }

    private function findRefundChildOnTransaction(
        object $transactionsService,
        Transaction $parentTx,
        string $withdrawalId
    ): ?Transaction {
        $fallbackProcessing = null;
        foreach ($transactionsService->getChildrenByTransactionId((int) $parentTx->id) as $child) {
            if ($child->type !== TransactionRecord::TYPE_REFUND) {
                continue;
            }
            $childRef = trim((string) $child->reference);
            if ($childRef === $withdrawalId) {
                return $child;
            }
            // Only fall back to an unbound processing child (empty reference); never
            // misbind a webhook onto a child that already belongs to another withdrawal_id.
            if ($child->status === TransactionRecord::STATUS_PROCESSING && $childRef === '' && $fallbackProcessing === null) {
                $fallbackProcessing = $child;
            }
        }

        return $fallbackProcessing;
    }

    /**
     * Count distinct Paymos withdrawal IDs that already ended in a confirmed failed/cancelled
     * state under the parent purchase transaction so subsequent retries pick `_r1`, `_r2`, ...
     */
    private function countConfirmedFailedRefundWithdrawals(?Transaction $parent, string $invoiceId): int
    {
        if ($parent === null || $parent->id === null) {
            return 0;
        }

        $children = CommercePlugin::getInstance()
            ->getTransactions()
            ->getChildrenByTransactionId((int) $parent->id);

        $failedWithdrawalIds = [];
        foreach ($children as $child) {
            if ($child->type !== TransactionRecord::TYPE_REFUND || $child->status !== TransactionRecord::STATUS_FAILED) {
                continue;
            }
            $ref = trim((string) $child->reference);
            if ($ref === '' || $ref === $invoiceId) {
                continue;
            }
            $code = strtolower(trim((string) $child->code));
            if (in_array($code, ['withdrawal.failed', 'withdrawal.cancelled', 'failed', 'cancelled'], true)) {
                $failedWithdrawalIds[$ref] = true;
            }
        }

        return count($failedWithdrawalIds);
    }

    private function hasExistingFailedChild(Transaction $transaction, string $reference): bool
    {
        if ($transaction->id === null) {
            return false;
        }

        $children = CommercePlugin::getInstance()
            ->getTransactions()
            ->getChildrenByTransactionId((int) $transaction->id);

        foreach ($children as $child) {
            if (
                $child->type === $transaction->type
                && $child->status === TransactionRecord::STATUS_FAILED
                && ($reference === '' || trim((string) $child->reference) === $reference)
            ) {
                return true;
            }
        }

        return false;
    }

    private function isOwnedTransaction(Transaction $transaction): bool
    {
        return $this->id !== null
            && $transaction->gatewayId !== null
            && (int) $transaction->gatewayId === (int) $this->id;
    }

    private function resolveCurrencyDecimals(string $currency): int
    {
        if (PaymosMapper::isCryptoCurrency($currency)) {
            return PaymosMapper::currencyDecimals($currency);
        }

        $subunit = null;
        try {
            $currencies = CommercePlugin::getInstance()?->getCurrencies();
            if ($currencies !== null && method_exists($currencies, 'getSubunitFor')) {
                $resolved = $currencies->getSubunitFor($currency);
                if (is_int($resolved)) {
                    $subunit = $resolved;
                }
            }
        } catch (\Throwable) {
            $subunit = null;
        }

        return PaymosMapper::currencyDecimals($currency, $subunit);
    }

    protected function createClientConfig(): ClientConfig
    {
        $apiKey = trim((string) $this->getApiKey());
        $apiSecret = trim((string) $this->getApiSecret());
        $projectId = trim((string) $this->getProjectId());
        $baseUrl = $this->getApiBaseUrl();

        if (!PaymosMapper::isAllowedApiBaseUrl($baseUrl)) {
            throw new \InvalidArgumentException('Paymos API base URL is not trusted.');
        }

        $environment = str_starts_with($apiKey, 'pk_test_') ? 'sandbox' : 'live';
        $webhookSecret = trim((string) $this->getWebhookSecret());
        if ($webhookSecret !== '' && !self::isWebhookSecretCompatibleWithApiKey($webhookSecret, $apiKey)) {
            throw new \InvalidArgumentException('Paymos webhook secret environment prefix does not match API key environment.');
        }

        CredentialSet::normalizeEnvironment($environment, [
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'project_id' => $projectId,
            'webhook_secret' => $webhookSecret !== '' ? $webhookSecret : 'whsec_unconfigured',
            'base_url' => $baseUrl,
        ]);

        return new ClientConfig($apiKey, $apiSecret, $baseUrl);
    }

    protected function createClient(): Client
    {
        return $this->createClientFromConfig($this->createClientConfig());
    }

    protected function createClientFromConfig(ClientConfig $config): Client
    {
        return new Client($config, $this->createHttpTransport(), $this->createClock());
    }

    protected function createHttpTransport(): ?TransportInterface
    {
        return null;
    }

    protected function createClock(): ?callable
    {
        return null;
    }

    protected function createEventStore(): CraftEventStore
    {
        return new CraftEventStore();
    }

    protected function nowTimestamp(): ?int
    {
        $clock = $this->createClock();

        return $clock !== null ? (int) $clock() : null;
    }

    /**
     * Build a canonical Paymos RFC 9457 ProblemDetails webhook HTTP error response
     * (`application/problem+json; charset=utf-8`).
     *
     * Uses `Response::FORMAT_RAW` with an explicitly JSON-encoded `$content` string and
     * `$data = null` so Craft/Yii2's `JsonResponseFormatter` never overwrites the
     * `Content-Type` header back to `application/json`.
     */
    private function webhookProblemResponse(
        WebResponse $response,
        int $status,
        string $code,
        string $detail,
        ?string $title = null
    ): WebResponse {
        $resolvedTitle = $title ?? (self::HTTP_STATUS_TITLES[$status] ?? 'Internal Server Error');
        $body = [
            'type' => self::PROBLEM_TYPE_BASE . $code,
            'title' => $resolvedTitle,
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ];

        $response->statusCode = $status;
        $response->format = WebResponse::FORMAT_RAW;
        $response->data = null;
        $response->content = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $headers = $response->getHeaders();
        $headers->set('Content-Type', self::PROBLEM_CONTENT_TYPE);
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Map an InvoiceReverseVerifier failure reason to a static allowlisted RFC 9457
     * `(code, detail)` pair so raw internal reason strings are never echoed over HTTP.
     *
     * @return array{code: string, detail: string}
     */
    private static function mapReverseVerificationProblem(string $reason): array
    {
        return match ($reason) {
            'environment_mismatch' => [
                'code' => 'environment_mismatch',
                'detail' => 'Invoice environment does not match this gateway configuration.',
            ],
            'project_mismatch' => [
                'code' => 'project_mismatch',
                'detail' => 'Invoice project does not match this gateway configuration.',
            ],
            'invoice_mismatch' => [
                'code' => 'invoice_mismatch',
                'detail' => 'Invoice identifier could not be verified against the Paymos API.',
            ],
            'external_order_mismatch' => [
                'code' => 'external_order_mismatch',
                'detail' => 'Invoice order reference does not match the Craft Commerce transaction.',
            ],
            'status_mismatch', 'event_type_status_mismatch' => [
                'code' => 'status_mismatch',
                'detail' => 'Live invoice status does not match the webhook event.',
            ],
            default => [
                'code' => 'invoice_verification_failed',
                'detail' => 'Live Paymos invoice reverse-verification failed.',
            ],
        };
    }

    /**
     * Sanitize control characters and redact configured secrets, Paymos secret
     * prefixes, and HMAC-SHA256 Authorization headers before writing to logs.
     */
    private function redactForLog(string $message): string
    {
        $sanitized = preg_replace('/[\r\n\0]+/', ' ', $message);
        $sanitized = is_string($sanitized) ? $sanitized : '';

        foreach ([$this->getApiSecret(), $this->getWebhookSecret()] as $secret) {
            if ($secret !== null && trim($secret) !== '') {
                $sanitized = str_replace(trim($secret), '[REDACTED]', $sanitized);
            }
        }

        $sanitized = (string) preg_replace(
            '/(?:sk_live_|sk_test_|whsec_)[A-Za-z0-9._-]+/',
            '[REDACTED]',
            $sanitized
        );
        $sanitized = (string) preg_replace(
            '/\bHMAC-SHA256\s+[^\s,;"\']+/i',
            'HMAC-SHA256 [REDACTED]',
            $sanitized
        );

        $sanitized = trim($sanitized);
        if (strlen($sanitized) > self::MAX_LOG_MESSAGE_LENGTH) {
            $sanitized = substr($sanitized, 0, self::MAX_LOG_MESSAGE_LENGTH) . '...';
        }

        return $sanitized;
    }

    private static function isNonTransientClientError(ApiException $e): bool
    {
        $status = $e->statusCode();

        return $status >= 400 && $status < 500 && $status !== 408 && $status !== 429;
    }

    private static function isWebhookSecretCompatibleWithApiKey(string $webhookSecret, string $apiKey): bool
    {
        if ($webhookSecret === '' || $apiKey === '') {
            return true;
        }

        $secretEnv = str_starts_with($webhookSecret, 'whsec_live_')
            ? 'live'
            : (str_starts_with($webhookSecret, 'whsec_test_') ? 'sandbox' : null);
        if ($secretEnv === null) {
            return true;
        }

        $keyEnv = str_starts_with($apiKey, 'pk_live_')
            ? 'live'
            : (str_starts_with($apiKey, 'pk_test_') ? 'sandbox' : null);
        if ($keyEnv === null) {
            return true;
        }

        return $secretEnv === $keyEnv;
    }

    private static function isPotentialCraftTransactionHash(string $externalOrderId): bool
    {
        if ($externalOrderId === '') {
            return true;
        }

        if (preg_match('/\A(?:craft_refund_|refund[-_]|nop[-_]|woo[-_]|wc[-_]|bagisto[-_]|bag[-_]|spree[-_]|pretix[-_]|whmcs[-_]|hostbill[-_]|clientexec[-_]|wisecp[-_]|billmanager[-_]|givewp[-_]|learnpress[-_]|lp[-_]|odoo[-_]|medusa[-_]|paymenter[-_]|foss[-_]|hikashop[-_]|shopify[-_]|foreign[-_]|other[-_]|external[-_]|dash[-_]|dashboard[-_])/i', $externalOrderId) === 1) {
            return false;
        }

        return preg_match('/\A(?:[A-Za-z0-9_-]{32}|tx_[A-Za-z0-9_-]{1,125}|hash_[A-Za-z0-9_-]{1,123})\z/', $externalOrderId) === 1;
    }

    private static function normalizeStrictPositiveDecimal(mixed $amount, int $decimals): ?string
    {
        if (is_int($amount)) {
            return $amount > 0 ? (string) $amount : null;
        }

        if (is_string($amount)) {
            $normalized = AmountGuard::normalizeDecimal($amount);

            return ($normalized !== null && $normalized !== '0' && $normalized[0] !== '-') ? $normalized : null;
        }

        if (is_float($amount)) {
            if (!is_finite($amount) || $amount <= 0.0) {
                return null;
            }

            $raw = (string) $amount;
            if (!str_contains($raw, 'E') && !str_contains($raw, 'e')) {
                $normalized = AmountGuard::normalizeDecimal($raw);
                if ($normalized !== null && $normalized !== '0' && $normalized[0] !== '-') {
                    return $normalized;
                }
            }

            try {
                return PaymosMapper::formatDecimalAmount($amount, max($decimals, 12));
            } catch (\InvalidArgumentException) {
                return null;
            }
        }

        return null;
    }

    private static function parseEnvString(?string $value, bool $parse): ?string
    {
        if (!$parse) {
            return $value;
        }
        if ($value === null) {
            return null;
        }

        $parsed = App::parseEnv($value);

        return is_string($parsed) ? $parsed : null;
    }
}
