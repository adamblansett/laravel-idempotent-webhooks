<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Data;

final readonly class VerifiedWebhook
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string|null>|string> $headers
     */
    public function __construct(
        public string $provider,
        public string $eventId,
        public ?string $eventType,
        public array $payload,
        public array $headers = [],
    ) {
    }
}
