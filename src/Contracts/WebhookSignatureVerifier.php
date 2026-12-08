<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Contracts;

use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use Illuminate\Http\Request;

interface WebhookSignatureVerifier
{
    /**
     * Verify the incoming webhook request signature and replay timestamp.
     *
     * @param array<string, mixed> $config
     * @throws InvalidWebhookSignatureException
     */
    public function verify(Request $request, array $config = []): void;
}
