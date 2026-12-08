<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Data;

final readonly class IdempotencyClaimResult
{
    public function __construct(
        public bool $acquired,
        public string $provider,
        public string $eventId,
        public string $status,
        public ?int $deliveryId = null,
        public string $driver = 'database',
    ) {
    }
}
