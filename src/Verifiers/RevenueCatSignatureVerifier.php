<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Verifiers;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class RevenueCatSignatureVerifier implements WebhookSignatureVerifier
{
    public function verify(Request $request, array $config = []): void
    {
        $provider = is_string($config['provider'] ?? null) ? $config['provider'] : 'revenuecat';
        $secret = is_string($config['secret'] ?? null) ? $config['secret'] : '';

        if ($secret === '') {
            throw InvalidWebhookSignatureException::missingSecret($provider);
        }

        $headerName = is_string($config['signature_header'] ?? null) && $config['signature_header'] !== ''
            ? $config['signature_header']
            : 'Authorization';

        $rawHeader = $request->header($headerName);
        if (! is_string($rawHeader) || trim($rawHeader) === '') {
            throw InvalidWebhookSignatureException::missingSignature($headerName);
        }

        $provided = trim($rawHeader);

        if (preg_match('/^Bearer(?:\s+(.*))?$/i', $provided, $matches) === 1) {
            $token = trim($matches[1] ?? '');
            if ($token === '') {
                throw InvalidWebhookSignatureException::malformedHeader($headerName);
            }
        } else {
            $token = $provided;
        }

        if (! hash_equals($secret, $token)) {
            throw InvalidWebhookSignatureException::invalidSignature();
        }
    }

    /**
     * Extract the RevenueCat event ID (event.id) from the JSON payload.
     *
     * @param array<string, mixed>|null $payload
     * @param array<string, mixed> $config
     */
    public function extractEventId(Request $request, ?array $payload = null, array $config = []): ?string
    {
        if ($payload === null) {
            $decoded = json_decode($request->getContent(), true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $configuredPath = $config['event_id_path'] ?? null;
        $paths = is_string($configuredPath) && $configuredPath !== ''
            ? array_values(array_unique([$configuredPath, 'event.id', 'id', 'event_id']))
            : ['event.id', 'id', 'event_id'];

        foreach ($paths as $path) {
            $value = Arr::get($payload, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
