<?php

declare(strict_types=1);

namespace Paymos\CraftCommerce\responses;

use craft\commerce\base\RequestResponseInterface;

/**
 * Craft Commerce RequestResponseInterface implementation for Paymos hosted
 * checkout redirects, invoice status checks, and refund responses.
 */
class PaymosResponse implements RequestResponseInterface
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_REDIRECT = 'redirect';
    public const STATUS_ERROR = 'error';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly string $status,
        private readonly array $data = [],
        private readonly string $transactionReference = '',
        private readonly string $message = '',
        private readonly string $code = '',
        private readonly string $redirectUrl = ''
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function redirectTo(string $url, string $invoiceId, array $data = []): self
    {
        return new self(
            status: self::STATUS_REDIRECT,
            data: $data,
            transactionReference: $invoiceId,
            message: 'Redirecting to Paymos hosted checkout.',
            code: 'redirect',
            redirectUrl: $url
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function success(string $reference, array $data = [], string $message = 'Payment confirmed.'): self
    {
        return new self(
            status: self::STATUS_SUCCESS,
            data: $data,
            transactionReference: $reference,
            message: $message,
            code: 'paid'
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function processing(string $reference, array $data = [], string $message = 'Refund initiated and awaiting settlement.'): self
    {
        return new self(
            status: self::STATUS_PROCESSING,
            data: $data,
            transactionReference: $reference,
            message: $message,
            code: 'processing'
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function error(string $message, string $reference = '', array $data = [], string $code = 'error'): self
    {
        return new self(
            status: self::STATUS_ERROR,
            data: $data,
            transactionReference: $reference,
            message: $message,
            code: $code
        );
    }

    /**
     * Alias for error() for clear failure semantics in gateway exception boundaries.
     *
     * @param array<string, mixed> $data
     */
    public static function failure(string $message, string $reference = '', array $data = [], string $code = 'error'): self
    {
        return self::error($message, $reference, $data, $code);
    }

    public function isSuccessful(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function isRedirect(): bool
    {
        return $this->status === self::STATUS_REDIRECT && $this->redirectUrl !== '';
    }

    public function getRedirectMethod(): string
    {
        return 'GET';
    }

    /**
     * @return array<string, mixed>
     */
    public function getRedirectData(): array
    {
        return [];
    }

    public function getRedirectUrl(): string
    {
        return $this->redirectUrl;
    }

    public function getTransactionReference(): string
    {
        return $this->transactionReference;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function redirect(): void
    {
        if ($this->redirectUrl !== '' && class_exists(\Craft::class)) {
            \Craft::$app->getResponse()->redirect($this->redirectUrl)->send();
        }
    }
}
