<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class WebhookReceived
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string|null>|string> $headers
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly array $payload,
        public readonly array $headers = [],
    ) {
    }
}
