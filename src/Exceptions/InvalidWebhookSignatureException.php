<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Exceptions;

use RuntimeException;

final class InvalidWebhookSignatureException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'invalid_signature',
        public readonly int $statusCode = 401,
    ) {
        parent::__construct($message, $statusCode);
    }

    public static function missingSecret(string $provider = 'default'): self
    {
        return new self(
            message: "Webhook signing secret is not configured for provider [{$provider}].",
            reason: 'missing_secret',
            statusCode: 500,
        );
    }

    public static function missingSignature(string $header): self
    {
        return new self(
            message: "Missing webhook signature header [{$header}].",
            reason: 'missing_signature',
            statusCode: 401,
        );
    }

    public static function malformedHeader(string $header): self
    {
        return new self(
            message: "Malformed webhook signature header [{$header}].",
            reason: 'malformed_signature_header',
            statusCode: 400,
        );
    }

    public static function missingTimestamp(string $header): self
    {
        return new self(
            message: "Missing webhook timestamp header [{$header}].",
            reason: 'missing_timestamp',
            statusCode: 400,
        );
    }

    public static function malformedTimestamp(string $header): self
    {
        return new self(
            message: "Malformed webhook timestamp header [{$header}].",
            reason: 'malformed_timestamp',
            statusCode: 400,
        );
    }

    public static function expiredTimestamp(int $timestamp, int $tolerance): self
    {
        return new self(
            message: "Webhook timestamp [{$timestamp}] is outside the {$tolerance}s replay tolerance window.",
            reason: 'expired_timestamp',
            statusCode: 401,
        );
    }

    public static function invalidSignature(): self
    {
        return new self(
            message: 'Webhook signature verification failed.',
            reason: 'invalid_signature',
            statusCode: 401,
        );
    }
}
