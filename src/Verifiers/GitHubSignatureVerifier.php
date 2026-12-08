<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Verifiers;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class GitHubSignatureVerifier implements WebhookSignatureVerifier
{
    public function verify(Request $request, array $config = []): void
    {
        $provider = is_string($config['provider'] ?? null) ? $config['provider'] : 'github';
        $secret = is_string($config['secret'] ?? null) ? $config['secret'] : '';

        if ($secret === '') {
            throw InvalidWebhookSignatureException::missingSecret($provider);
        }

        $headerName = is_string($config['signature_header'] ?? null) && $config['signature_header'] !== ''
            ? $config['signature_header']
            : 'X-Hub-Signature-256';

        $rawSignature = $request->header($headerName);
        if (! is_string($rawSignature) || trim($rawSignature) === '') {
            throw InvalidWebhookSignatureException::missingSignature($headerName);
        }

        $provided = trim($rawSignature);
        if (! str_starts_with(strtolower($provided), 'sha256=')) {
            throw InvalidWebhookSignatureException::malformedHeader($headerName);
        }

        $digest = substr($provided, 7);
        if ($digest === '' || ! ctype_xdigit($digest)) {
            throw InvalidWebhookSignatureException::malformedHeader($headerName);
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, strtolower($digest))) {
            throw InvalidWebhookSignatureException::invalidSignature();
        }
    }

    /**
     * Extract the GitHub delivery ID from X-GitHub-Delivery with payload fallback.
     *
     * @param array<string, mixed>|null $payload
     * @param array<string, mixed> $config
     */
    public function extractEventId(Request $request, ?array $payload = null, array $config = []): ?string
    {
        $headerName = is_string($config['event_id_header'] ?? null) && $config['event_id_header'] !== ''
            ? $config['event_id_header']
            : 'X-GitHub-Delivery';

        $headerValue = $request->header($headerName);
        if (is_string($headerValue) && trim($headerValue) !== '') {
            return trim($headerValue);
        }

        if ($payload === null) {
            $decoded = json_decode($request->getContent(), true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $configuredPath = $config['event_id_path'] ?? null;
        $paths = is_string($configuredPath) && $configuredPath !== ''
            ? array_values(array_unique([$configuredPath, 'id', 'delivery_id', 'event.id', 'event_id']))
            : ['id', 'delivery_id', 'event.id', 'event_id'];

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
