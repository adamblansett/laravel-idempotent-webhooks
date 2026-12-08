<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Verifiers;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class StripeSignatureVerifier implements WebhookSignatureVerifier
{
    public function verify(Request $request, array $config = []): void
    {
        $provider = is_string($config['provider'] ?? null) ? $config['provider'] : 'stripe';
        $secret = is_string($config['secret'] ?? null) ? $config['secret'] : '';

        if ($secret === '') {
            throw InvalidWebhookSignatureException::missingSecret($provider);
        }

        $headerName = is_string($config['signature_header'] ?? null) && $config['signature_header'] !== ''
            ? $config['signature_header']
            : 'Stripe-Signature';

        $header = $request->header($headerName);
        if (! is_string($header) || trim($header) === '') {
            throw InvalidWebhookSignatureException::missingSignature($headerName);
        }

        [$timestamp, $signatures] = $this->parseHeader($header, $headerName);

        $tolerance = isset($config['tolerance']) ? (int) $config['tolerance'] : 300;
        $now = CarbonImmutable::now()->getTimestamp();

        if ($tolerance > 0 && abs($now - $timestamp) > $tolerance) {
            throw InvalidWebhookSignatureException::expiredTimestamp($timestamp, $tolerance);
        }

        $signedPayload = $timestamp . '.' . $request->getContent();
        $expected = hash_hmac('sha256', $signedPayload, $secret);

        foreach ($signatures as $candidate) {
            if (hash_equals($expected, strtolower($candidate))) {
                return;
            }
        }

        throw InvalidWebhookSignatureException::invalidSignature();
    }

    /**
     * @return array{0: int, 1: non-empty-list<string>}
     */
    private function parseHeader(string $header, string $headerName): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || ! str_contains($segment, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $segment, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === 't') {
                if ($value === '' || ! ctype_digit($value)) {
                    throw InvalidWebhookSignatureException::malformedHeader($headerName);
                }
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw InvalidWebhookSignatureException::malformedHeader($headerName);
        }

        return [$timestamp, $signatures];
    }
}
