<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class WebhookReplayDetected
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType = null,
        public readonly string $existingStatus = 'received',
        public readonly ?int $deliveryId = null,
    ) {
    }
}
