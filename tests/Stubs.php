<?php

declare(strict_types=1);

/**
 * Lightweight Craft CMS 5 / Craft Commerce 5 test doubles so the full
 * Paymos\CraftCommerce\Plugin, Gateway, CraftEventStore, PaymosMapper,
 * and PaymosResponse classes can be exercised end-to-end without installing
 * the full Craft CMS vendor tree.
 */

namespace yii\base {
    if (!class_exists(NotSupportedException::class)) {
        class NotSupportedException extends \Exception
        {
        }
    }

    if (!class_exists(Event::class)) {
        class Event
        {
            /** @var array<string, array<string, list<callable>>> */
            public static array $handlers = [];

            public static function on(string $class, string $name, callable $handler): void
            {
                self::$handlers[$class][$name][] = $handler;
            }

            public static function trigger(string $class, string $name, object $event): void
            {
                foreach (self::$handlers[$class][$name] ?? [] as $handler) {
                    $handler($event);
                }
            }

            public static function reset(): void
            {
                self::$handlers = [];
            }
        }
    }
}

namespace craft\events {
    if (!class_exists(RegisterComponentTypesEvent::class)) {
        class RegisterComponentTypesEvent
        {
            /** @var list<string> */
            public array $types = [];
        }
    }
}

namespace craft\base {
    if (!class_exists(Plugin::class)) {
        abstract class Plugin
        {
            public string $schemaVersion = '1.0.0';

            public function init(): void
            {
            }
        }
    }
}

namespace craft\helpers {
    if (!class_exists(App::class)) {
        class App
        {
            /** @var array<string, mixed> */
            public static array $env = [];

            public static function parseEnv(?string $str): string|bool|null
            {
                if ($str === null) {
                    return null;
                }
                if (str_starts_with($str, '$')) {
                    $name = substr($str, 1);

                    return array_key_exists($name, self::$env) ? self::$env[$name] : null;
                }

                return $str;
            }
        }
    }
}

namespace craft\web {
    if (!class_exists(HeaderCollection::class)) {
        class HeaderCollection
        {
            /** @var array<string, string> */
            private array $headers = [];

            /** @param array<string, string> $headers */
            public function __construct(array $headers = [])
            {
                foreach ($headers as $k => $v) {
                    $this->headers[strtolower($k)] = $v;
                }
            }

            public function get(string $name, mixed $default = null): mixed
            {
                return $this->headers[strtolower($name)] ?? $default;
            }

            public function set(string $name, string $value = ''): self
            {
                $this->headers[strtolower($name)] = $value;

                return $this;
            }

            public function has(string $name): bool
            {
                return array_key_exists(strtolower($name), $this->headers);
            }

            /** @return array<string, string> */
            public function toArray(): array
            {
                return $this->headers;
            }
        }
    }

    if (!class_exists(Request::class)) {
        class Request
        {
            public string $rawBody = '';
            public HeaderCollection $headers;

            /** @param array<string, string> $headers */
            public function __construct(string $rawBody = '', array $headers = [])
            {
                $this->rawBody = $rawBody;
                $this->headers = new HeaderCollection($headers);
            }

            public function getRawBody(): string
            {
                return $this->rawBody;
            }

            public function getHeaders(): HeaderCollection
            {
                return $this->headers;
            }
        }
    }

    if (!class_exists(Response::class)) {
        class Response
        {
            public const FORMAT_RAW = 'raw';
            public const FORMAT_JSON = 'json';

            public string $format = '';
            public int $statusCode = 200;
            public mixed $data = null;
            public ?string $content = null;
            public HeaderCollection $headers;
            public ?string $redirectedTo = null;

            public function __construct()
            {
                $this->headers = new HeaderCollection();
            }

            public function getHeaders(): HeaderCollection
            {
                return $this->headers;
            }

            /**
             * Mirrors yii\web\Response::prepare() + JsonResponseFormatter behavior so tests
             * verify FORMAT_RAW preserves application/problem+json; charset=utf-8 without
             * being clobbered by Yii2's JsonResponseFormatter.
             */
            public function prepare(): void
            {
                if ($this->format === self::FORMAT_JSON) {
                    $this->headers->set('Content-Type', 'application/json; charset=UTF-8');
                    $this->content = json_encode($this->data, JSON_THROW_ON_ERROR);
                } elseif ($this->format === self::FORMAT_RAW) {
                    if ($this->data !== null) {
                        $this->content = is_string($this->data) ? $this->data : (string) $this->data;
                    }
                }
            }

            public function redirect(string $url): self
            {
                $this->redirectedTo = $url;

                return $this;
            }

            public function send(): void
            {
            }
        }
    }

    if (!class_exists(View::class)) {
        class View
        {
            public const TEMPLATE_MODE_CP = 'cp';
            public const TEMPLATE_MODE_SITE = 'site';

            private string $mode = self::TEMPLATE_MODE_SITE;

            public function getTemplateMode(): string
            {
                return $this->mode;
            }

            public function setTemplateMode(string $mode): void
            {
                $this->mode = $mode;
            }

            /** @param array<string, mixed> $variables */
            public function renderTemplate(string $template, array $variables = []): string
            {
                return $template . ':' . implode(',', array_keys($variables));
            }
        }
    }
}

namespace craft\commerce\base {
    if (!interface_exists(RequestResponseInterface::class)) {
        interface RequestResponseInterface
        {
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
        }
    }

    if (!class_exists(Gateway::class)) {
        abstract class Gateway
        {
            public ?int $id = null;

            /** @var array<string, list<string>> */
            private array $errors = [];

            public function getSettings(): array
            {
                return [];
            }

            public function defineRules(): array
            {
                return [];
            }

            public function addError(string $attribute, string $error = ''): void
            {
                $this->errors[$attribute][] = $error;
            }

            /** @return array<string, list<string>> */
            public function getErrors(?string $attribute = null): array
            {
                if ($attribute !== null) {
                    return $this->errors[$attribute] ?? [];
                }

                return $this->errors;
            }

            public function validate(): bool
            {
                $this->errors = [];
                foreach ($this->defineRules() as $rule) {
                    $attrs = is_array($rule[0]) ? $rule[0] : [$rule[0]];
                    $validator = $rule[1];
                    $skipOnEmpty = array_key_exists('skipOnEmpty', $rule) ? (bool) $rule['skipOnEmpty'] : true;
                    if ($validator === 'required') {
                        foreach ($attrs as $attr) {
                            $getter = 'get' . ucfirst($attr);
                            $val = method_exists($this, $getter) ? $this->$getter() : null;
                            if ($val === null || trim((string) $val) === '') {
                                $this->addError($attr, "{$attr} cannot be blank.");
                            }
                        }
                    } elseif ($validator === 'safe') {
                        continue;
                    } elseif (is_string($validator) && method_exists($this, $validator)) {
                        foreach ($attrs as $attr) {
                            $getter = 'get' . ucfirst($attr);
                            $val = method_exists($this, $getter) ? $this->$getter() : null;
                            if ($skipOnEmpty && ($val === null || $val === '' || $val === [])) {
                                continue;
                            }
                            $this->$validator($attr);
                        }
                    }
                }

                return $this->errors === [];
            }

            public function supportsPartialPayment(): bool
            {
                return true;
            }

            public function cpPaymentsEnabled(): bool
            {
                return true;
            }

            public function getTransactionHashFromWebhook(): ?string
            {
                return null;
            }

            public function transactionSupportsRefund(\craft\commerce\models\Transaction $transaction): bool
            {
                return true;
            }
        }
    }
}

namespace craft\commerce\models\payments {
    if (!class_exists(BasePaymentForm::class)) {
        abstract class BasePaymentForm
        {
        }
    }

    if (!class_exists(OffsitePaymentForm::class)) {
        class OffsitePaymentForm extends BasePaymentForm
        {
        }
    }
}

namespace craft\commerce\models {
    if (!class_exists(PaymentSource::class)) {
        class PaymentSource
        {
        }
    }

    if (!class_exists(LineItem::class)) {
        class LineItem
        {
            public string $description = '';
            public ?string $note = null;
            public int $qty = 1;
            public string|int|float $salePrice = 0;

            public function __construct(string $description, int $qty, string|int|float $salePrice, ?string $note = null)
            {
                $this->description = $description;
                $this->qty = $qty;
                $this->salePrice = $salePrice;
                $this->note = $note;
            }

            public function getDescription(): string
            {
                return $this->description;
            }
        }
    }

    if (!class_exists(Transaction::class)) {
        class Transaction
        {
            public ?int $id = null;
            public ?int $parentId = null;
            public ?int $orderId = null;
            public ?int $gatewayId = null;
            public string $hash = '';
            public string $type = \craft\commerce\records\Transaction::TYPE_PURCHASE;
            public string $status = \craft\commerce\records\Transaction::STATUS_PENDING;
            public string|int|float $amount = 0;
            public string $currency = 'USD';
            public string|int|float $paymentAmount = 0;
            public string $paymentCurrency = 'USD';
            public float $paymentRate = 1.0;
            public ?string $reference = null;
            public ?string $code = null;
            public ?string $message = null;
            public mixed $response = null;

            private ?\craft\commerce\elements\Order $order = null;
            private ?Transaction $parent = null;

            public function setOrder(?\craft\commerce\elements\Order $order): void
            {
                $this->order = $order;
                $this->orderId = $order?->id;
            }

            public function getOrder(): ?\craft\commerce\elements\Order
            {
                return $this->order;
            }

            public function setParent(?Transaction $parent): void
            {
                $this->parent = $parent;
                $this->parentId = $parent?->id;
            }

            public function getParent(): ?Transaction
            {
                return $this->parent;
            }
        }
    }
}

namespace craft\commerce\records {
    if (!class_exists(Transaction::class)) {
        class Transaction
        {
            public const TYPE_PURCHASE = 'purchase';
            public const TYPE_AUTHORIZE = 'authorize';
            public const TYPE_CAPTURE = 'capture';
            public const TYPE_REFUND = 'refund';

            public const STATUS_PENDING = 'pending';
            public const STATUS_REDIRECT = 'redirect';
            public const STATUS_PROCESSING = 'processing';
            public const STATUS_SUCCESS = 'success';
            public const STATUS_FAILED = 'failed';
        }
    }
}

namespace craft\commerce\elements {
    if (!class_exists(Order::class)) {
        class Order
        {
            public ?int $id = 1;
            public ?string $reference = 'ORD-1001';
            public ?string $email = null;
            public string $currency = 'USD';
            public string $paymentCurrency = 'USD';
            public string|int|float $totalPrice = 0;
            public string|int|float|null $outstandingBalance = null;
            public string|int|float|null $paymentAmount = null;
            public ?\DateTimeInterface $dateCancelled = null;
            public int $paidInfoUpdateCalls = 0;

            /** @var list<\craft\commerce\models\LineItem> */
            public array $lineItems = [];

            /** @return list<\craft\commerce\models\LineItem> */
            public function getLineItems(): array
            {
                return $this->lineItems;
            }

            public function getTotalPrice(): float
            {
                return (float) $this->totalPrice;
            }

            public function getOutstandingBalance(): float
            {
                return $this->outstandingBalance !== null ? (float) $this->outstandingBalance : (float) $this->totalPrice;
            }

            public function getPaymentAmount(): float
            {
                return $this->paymentAmount !== null ? (float) $this->paymentAmount : $this->getOutstandingBalance();
            }

            public function updateOrderPaidInformation(): void
            {
                $this->paidInfoUpdateCalls++;
            }
        }
    }
}

namespace craft\commerce\services {
    use craft\commerce\elements\Order;
    use craft\commerce\models\Transaction;
    use craft\commerce\records\Transaction as TransactionRecord;

    if (!class_exists(Gateways::class)) {
        class Gateways
        {
            public const EVENT_REGISTER_GATEWAY_TYPES = 'registerGatewayTypes';
        }
    }

    if (!class_exists(Currencies::class)) {
        class Currencies
        {
            /** @var array<string, int> */
            public array $subunits = [
                'USD' => 2,
                'EUR' => 2,
                'KWD' => 3,
                'BHD' => 3,
                'OMR' => 3,
                'JPY' => 0,
                'KRW' => 0,
            ];

            public function getSubunitFor(string $currency): int
            {
                $iso = strtoupper(trim($currency));
                if (!isset($this->subunits[$iso])) {
                    throw new \RuntimeException("Unknown ISO currency: {$iso}");
                }

                return $this->subunits[$iso];
            }
        }
    }

    if (!class_exists(Transactions::class)) {
        class Transactions
        {
            /** @var array<int, Transaction> */
            public array $byId = [];
            public int $nextId = 1;
            public bool $failNextSave = false;

            public function reset(): void
            {
                $this->byId = [];
                $this->nextId = 1;
                $this->failNextSave = false;
            }

            public function add(Transaction $tx): Transaction
            {
                if ($tx->id === null) {
                    $tx->id = $this->nextId++;
                }
                if ($tx->hash === '') {
                    $tx->hash = 'txhash_' . $tx->id;
                }
                $this->byId[$tx->id] = $tx;

                return $tx;
            }

            public function createTransaction(?Order $order = null, ?Transaction $parentTransaction = null, ?string $typeOverride = null): Transaction
            {
                $tx = new Transaction();
                $tx->status = TransactionRecord::STATUS_PENDING;
                $tx->hash = 'child_' . bin2hex(random_bytes(8));

                if ($parentTransaction !== null) {
                    $tx->setParent($parentTransaction);
                    $tx->gatewayId = $parentTransaction->gatewayId;
                    $tx->amount = $parentTransaction->amount;
                    $tx->currency = $parentTransaction->currency;
                    $tx->paymentAmount = $parentTransaction->paymentAmount;
                    $tx->paymentCurrency = $parentTransaction->paymentCurrency;
                    $tx->paymentRate = $parentTransaction->paymentRate;
                    $tx->setOrder($parentTransaction->getOrder());
                    $tx->reference = $parentTransaction->reference;
                    $tx->type = $typeOverride ?? $parentTransaction->type;
                } elseif ($order !== null) {
                    $tx->setOrder($order);
                    $tx->currency = $order->currency;
                    $tx->paymentCurrency = $order->paymentCurrency;
                    $tx->type = $typeOverride ?? TransactionRecord::TYPE_PURCHASE;
                }

                return $tx;
            }

            public function saveTransaction(Transaction $model, bool $runValidation = true): bool
            {
                if ($this->failNextSave) {
                    $this->failNextSave = false;

                    return false;
                }
                if ($model->id !== null) {
                    throw new \RuntimeException('Transactions cannot be modified.');
                }

                $this->add($model);
                if ($model->status === TransactionRecord::STATUS_SUCCESS) {
                    $model->getOrder()?->updateOrderPaidInformation();
                }

                return true;
            }

            public function getTransactionByHash(string $hash): ?Transaction
            {
                foreach ($this->byId as $tx) {
                    if ($tx->hash === $hash) {
                        return $tx;
                    }
                }

                return null;
            }

            public function getTransactionByReference(string $reference): ?Transaction
            {
                foreach ($this->byId as $tx) {
                    if ($tx->reference === $reference) {
                        return $tx;
                    }
                }

                return null;
            }

            /** @return list<Transaction> */
            public function getChildrenByTransactionId(int $transactionId): array
            {
                $children = [];
                foreach ($this->byId as $tx) {
                    if ($tx->parentId === $transactionId) {
                        $children[] = $tx;
                    }
                }

                return $children;
            }

            /** @return list<Transaction> */
            public function getAllTransactionsByOrderId(int $orderId): array
            {
                $result = [];
                foreach ($this->byId as $tx) {
                    if ($tx->orderId === $orderId) {
                        $result[] = $tx;
                    }
                }

                return $result;
            }

            public function isTransactionSuccessful(Transaction $transaction): bool
            {
                if ($transaction->status === TransactionRecord::STATUS_SUCCESS) {
                    return true;
                }
                if ($transaction->id === null) {
                    return false;
                }
                foreach ($this->byId as $tx) {
                    if (
                        $tx->parentId === $transaction->id
                        && $tx->status === TransactionRecord::STATUS_SUCCESS
                        && $tx->orderId === $transaction->orderId
                    ) {
                        return true;
                    }
                }

                return false;
            }

            /**
             * Mirrors Craft Commerce 5 Transactions::refundableAmountForTransaction().
             */
            public function refundableAmountForTransaction(Transaction $transaction): float
            {
                $refunded = 0.0;
                foreach ($this->byId as $tx) {
                    if (
                        $tx->type === TransactionRecord::TYPE_REFUND
                        && $tx->status === TransactionRecord::STATUS_SUCCESS
                        && $tx->orderId === $transaction->orderId
                        && $tx->parentId === $transaction->id
                    ) {
                        $refunded += (float) $tx->paymentAmount;
                    }
                }

                return max(0.0, (float) $transaction->paymentAmount - $refunded);
            }
        }
    }
}

namespace craft\commerce {
    use craft\commerce\services\Currencies;
    use craft\commerce\services\Transactions;

    if (!class_exists(Plugin::class)) {
        class Plugin
        {
            private static ?self $instance = null;
            private Transactions $transactions;
            private Currencies $currencies;

            public function __construct()
            {
                $this->transactions = new Transactions();
                $this->currencies = new Currencies();
            }

            public static function getInstance(): self
            {
                if (self::$instance === null) {
                    self::$instance = new self();
                }

                return self::$instance;
            }

            public function getTransactions(): Transactions
            {
                return $this->transactions;
            }

            public function getCurrencies(): Currencies
            {
                return $this->currencies;
            }
        }
    }
}

namespace {
    if (!class_exists(\TestCache::class)) {
        class TestCache
        {
            /** @var array<string, mixed> */
            public array $items = [];

            public function get(string $key): mixed
            {
                return $this->items[$key] ?? false;
            }

            public function set(string $key, mixed $value, int $duration = 0): bool
            {
                $this->items[$key] = $value;

                return true;
            }

            public function flush(): void
            {
                $this->items = [];
            }
        }
    }

    if (!class_exists(\TestMutex::class)) {
        class TestMutex
        {
            /** @var array<string, bool> */
            public array $locks = [];

            public function acquire(string $name, int $timeout = 0): bool
            {
                if (!empty($this->locks[$name])) {
                    return false;
                }
                $this->locks[$name] = true;

                return true;
            }

            public function release(string $name): bool
            {
                unset($this->locks[$name]);

                return true;
            }
        }
    }

    if (!class_exists(\TestCraftApp::class)) {
        class TestCraftApp
        {
            public \craft\web\Request $request;
            public \craft\web\Response $response;
            public \craft\web\View $view;
            public \TestCache $cache;
            public \TestMutex $mutex;

            public function __construct()
            {
                $this->request = new \craft\web\Request();
                $this->response = new \craft\web\Response();
                $this->view = new \craft\web\View();
                $this->cache = new \TestCache();
                $this->mutex = new \TestMutex();
            }

            public function getRequest(): \craft\web\Request
            {
                return $this->request;
            }

            public function getResponse(): \craft\web\Response
            {
                return $this->response;
            }

            public function getView(): \craft\web\View
            {
                return $this->view;
            }

            public function getCache(): \TestCache
            {
                return $this->cache;
            }

            public function getMutex(): \TestMutex
            {
                return $this->mutex;
            }
        }
    }

    if (!class_exists(\Craft::class)) {
        class Craft
        {
            public static \TestCraftApp $app;

            /** @var list<array{level: string, message: string, category: string}> */
            public static array $logs = [];

            public static function t(string $category, string $message): string
            {
                return $message;
            }

            public static function info(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'info', 'message' => $message, 'category' => $category];
            }

            public static function warning(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'warning', 'message' => $message, 'category' => $category];
            }

            public static function error(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'error', 'message' => $message, 'category' => $category];
            }

            public static function resetLogs(): void
            {
                self::$logs = [];
            }
        }
    }
}
