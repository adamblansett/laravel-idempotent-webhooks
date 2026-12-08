<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class WebhookSignatureFailed
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param array<string, list<string|null>|string> $headers
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $reason,
        public readonly string $message,
        public readonly array $headers = [],
        public readonly ?string $ipAddress = null,
    ) {
    }
}
