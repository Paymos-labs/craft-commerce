<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\gateways;

use Craft;
use craft\commerce\base\Gateway as BaseGateway;
use craft\commerce\base\RequestResponseInterface;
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
use Paymos\CraftCommerce\services\PaymosMapper;
use Paymos\Exception\ApiException;
use Paymos\Webhook\WebhookVerifier;
use yii\base\NotSupportedException;

/**
 * Paymos Stablecoin Checkout gateway for Craft Commerce 5.x.
 */
class Gateway extends BaseGateway
{
    private ?string $_apiKey = null;
    private ?string $_apiSecret = null;
    private ?string $_projectId = null;
    private ?string $_webhookSecret = null;
    private ?string $_defaultNetwork = null;
    private ?string $_apiBaseUrl = 'https://api.paymos.io';

    public static function displayName(): string
    {
        return Craft::t('paymos-commerce', 'Paymos Stablecoin Checkout');
    }

    public function getApiKey(bool $parse = true): ?string
    {
        return $parse ? App::parseEnv($this->_apiKey) : $this->_apiKey;
    }

    public function setApiKey(?string $value): void
    {
        $this->_apiKey = $value;
    }

    public function getApiSecret(bool $parse = true): ?string
    {
        return $parse ? App::parseEnv($this->_apiSecret) : $this->_apiSecret;
    }

    public function setApiSecret(?string $value): void
    {
        $this->_apiSecret = $value;
    }

    public function getProjectId(bool $parse = true): ?string
    {
        return $parse ? App::parseEnv($this->_projectId) : $this->_projectId;
    }

    public function setProjectId(?string $value): void
    {
        $this->_projectId = $value;
    }

    public function getWebhookSecret(bool $parse = true): ?string
    {
        return $parse ? App::parseEnv($this->_webhookSecret) : $this->_webhookSecret;
    }

    public function setWebhookSecret(?string $value): void
    {
        $this->_webhookSecret = $value;
    }

    public function getDefaultNetwork(bool $parse = true): ?string
    {
        return $parse ? App::parseEnv($this->_defaultNetwork) : $this->_defaultNetwork;
    }

    public function setDefaultNetwork(?string $value): void
    {
        $this->_defaultNetwork = $value;
    }

    public function getApiBaseUrl(bool $parse = true): string
    {
        $val = $parse ? App::parseEnv($this->_apiBaseUrl) : $this->_apiBaseUrl;

        return (is_string($val) && trim($val) !== '') ? rtrim(trim($val), '/') : 'https://api.paymos.io';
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

        return $rules;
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
        $order = $transaction->getOrder();
        $lineItems = [];
        if ($order !== null) {
            foreach ($order->getLineItems() as $item) {
                $lineItems[] = [
                    'title' => (string) $item->getDescription(),
                    'description' => $item->note ? (string) $item->note : null,
                    'quantity' => (int) $item->qty,
                    'unitAmount' => PaymosMapper::formatDecimalAmount((float) $item->salePrice),
                ];
            }
        }

        $payload = PaymosMapper::buildInvoicePayload(
            projectId: (string) $this->getProjectId(),
            amount: (float) $transaction->paymentAmount,
            currency: (string) $transaction->paymentCurrency,
            externalOrderId: (string) $transaction->hash,
            defaultNetwork: $this->getDefaultNetwork(),
            clientId: $order?->email ?: null,
            lineItems: $lineItems
        );

        try {
            $invoice = $this->createClient()->invoices()->create($payload);
        } catch (ApiException $e) {
            return PaymosResponse::error($e->getMessage(), '', [], (string) $e->getCode());
        }

        $invoiceId = (string) ($invoice['invoice_id'] ?? ($invoice['id'] ?? ''));
        $checkoutUrl = PaymosMapper::extractCheckoutUrl($invoice);
        if ($invoiceId === '' || $checkoutUrl === null) {
            return PaymosResponse::error('Paymos did not return a hosted checkout URL.', $invoiceId, $invoice);
        }

        return PaymosResponse::redirectTo($checkoutUrl, $invoiceId, $invoice);
    }

    public function completePurchase(Transaction $transaction): RequestResponseInterface
    {
        $invoiceId = trim((string) $transaction->reference);
        if ($invoiceId === '') {
            return PaymosResponse::error('Missing Paymos invoice reference on transaction.');
        }

        try {
            $invoice = $this->createClient()->invoices()->get($invoiceId);
        } catch (ApiException $e) {
            return PaymosResponse::error($e->getMessage(), $invoiceId, [], (string) $e->getCode());
        }

        $status = (string) ($invoice['status'] ?? '');
        $outcome = PaymosMapper::mapInvoiceOutcome(null, $status);

        if ($outcome === 'success') {
            $expectedAmount = PaymosMapper::formatDecimalAmount((float) $transaction->paymentAmount);
            if (!PaymosMapper::isInvoiceSafeForTransaction($invoice, $expectedAmount, (string) $transaction->paymentCurrency)) {
                return PaymosResponse::error(
                    'Paymos invoice amount/currency mismatch with Craft Commerce transaction; manual review required.',
                    $invoiceId,
                    $invoice,
                    'amount_mismatch'
                );
            }

            return PaymosResponse::success($invoiceId, $invoice, 'Paymos invoice settled.');
        }

        if ($outcome === 'processing') {
            return PaymosResponse::processing($invoiceId, $invoice, "Paymos invoice status: {$status}.");
        }

        return PaymosResponse::error("Paymos invoice ended with status: {$status}.", $invoiceId, $invoice, $status);
    }

    public function refund(Transaction $transaction): RequestResponseInterface
    {
        $parent = $transaction->getParent();
        $invoiceId = trim((string) ($parent?->reference ?? $transaction->reference));
        if ($invoiceId === '') {
            return PaymosResponse::error('Cannot refund: missing original Paymos invoice ID.');
        }

        $externalOrderId = PaymosMapper::buildRefundExternalOrderId((string) $transaction->hash);
        try {
            $refund = $this->createClient()->refunds()->create($invoiceId, 'full', $externalOrderId);
        } catch (ApiException $e) {
            return PaymosResponse::error($e->getMessage(), $invoiceId, [], (string) $e->getCode());
        }

        $refundId = (string) ($refund['withdrawal_id'] ?? ($refund['id'] ?? $invoiceId));
        $status = strtolower((string) ($refund['status'] ?? 'pending'));
        if ($status === 'completed') {
            return PaymosResponse::success($refundId, $refund, 'Paymos refund completed.');
        }
        if ($status === 'failed' || $status === 'cancelled') {
            return PaymosResponse::error("Paymos refund {$status}.", $refundId, $refund, $status);
        }

        return PaymosResponse::processing($refundId, $refund, "Paymos refund initiated ({$status}).");
    }

    public function processWebHook(): WebResponse
    {
        $response = Craft::$app->getResponse();
        $response->format = WebResponse::FORMAT_JSON;

        $secret = trim((string) $this->getWebhookSecret());
        if ($secret === '') {
            $response->statusCode = 500;
            $response->data = ['error' => 'Webhook secret is not configured.'];

            return $response;
        }

        $request = Craft::$app->getRequest();
        $signature = (string) $request->getHeaders()->get('X-Webhook-Signature', '');
        $rawBody = $request->getRawBody();

        try {
            $verifier = new WebhookVerifier($secret);
            $event = $verifier->decodeVerifiedPayload($signature, $rawBody);
        } catch (\Throwable $e) {
            $response->statusCode = 400;
            $response->data = ['error' => 'Invalid Paymos webhook signature or payload.'];

            return $response;
        }

        $eventType = (string) ($event['event_type'] ?? '');
        $data = isset($event['data']) && is_array($event['data']) ? $event['data'] : [];
        $invoiceId = (string) ($data['invoice_id'] ?? ($data['id'] ?? ''));
        $externalOrderId = (string) ($data['order']['external_id'] ?? ($data['external_order_id'] ?? ''));

        $transactionsService = CommercePlugin::getInstance()->getTransactions();
        $transaction = $externalOrderId !== '' ? $transactionsService->getTransactionByHash($externalOrderId) : null;
        if ($transaction === null && $invoiceId !== '') {
            $transaction = $transactionsService->getTransactionByReference($invoiceId);
        }

        if ($transaction === null) {
            $response->statusCode = 200;
            $response->data = ['received' => true, 'matched' => false];

            return $response;
        }

        $outcome = PaymosMapper::mapInvoiceOutcome($eventType, (string) ($data['status'] ?? ''));
        if ($outcome === 'success') {
            $expectedAmount = PaymosMapper::formatDecimalAmount((float) $transaction->paymentAmount);
            if (!PaymosMapper::isInvoiceSafeForTransaction($data, $expectedAmount, (string) $transaction->paymentCurrency)) {
                $response->statusCode = 200;
                $response->data = ['received' => true, 'status' => 'amount_mismatch_manual_review'];

                return $response;
            }
            $child = $transactionsService->createTransaction(null, $transaction);
            $child->status = TransactionRecord::STATUS_SUCCESS;
            $child->reference = $invoiceId ?: $transaction->reference;
            $child->code = $eventType;
            $child->message = 'Confirmed via Paymos webhook.';
            $child->response = $event;
            $transactionsService->saveTransaction($child);
            $transaction->getOrder()?->updateOrderPaidInformation();
        } elseif ($outcome === 'failed') {
            $child = $transactionsService->createTransaction(null, $transaction);
            $child->status = TransactionRecord::STATUS_FAILED;
            $child->reference = $invoiceId ?: $transaction->reference;
            $child->code = $eventType;
            $child->message = "Paymos webhook reported {$eventType}.";
            $child->response = $event;
            $transactionsService->saveTransaction($child);
        }

        $response->statusCode = 200;
        $response->data = ['received' => true, 'outcome' => $outcome];

        return $response;
    }

    private function createClient(): Client
    {
        $config = new ClientConfig(
            (string) $this->getApiKey(),
            (string) $this->getApiSecret(),
            $this->getApiBaseUrl()
        );

        return new Client($config);
    }
}
