<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Contracts;

use AdamBlansett\IdempotentWebhooks\Data\VerifiedWebhook;

interface WebhookHandler
{
    public function handle(VerifiedWebhook $webhook): void;
}
