<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Verifiers;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

final class HmacSignatureVerifier implements WebhookSignatureVerifier
{
    public function verify(Request $request, array $config = []): void
    {
        $provider = is_string($config['provider'] ?? null) ? $config['provider'] : 'default';
        $secret = is_string($config['secret'] ?? null) ? $config['secret'] : '';

        if ($secret === '') {
            throw InvalidWebhookSignatureException::missingSecret($provider);
        }

        $signatureHeader = is_string($config['signature_header'] ?? null) && $config['signature_header'] !== ''
            ? $config['signature_header']
            : 'X-Webhook-Signature';

        $timestampHeader = array_key_exists('timestamp_header', $config)
            ? (is_string($config['timestamp_header']) && $config['timestamp_header'] !== '' ? $config['timestamp_header'] : null)
            : 'X-Webhook-Timestamp';

        $requireTimestamp = (bool) ($config['require_timestamp'] ?? ($timestampHeader !== null));
        $tolerance = isset($config['tolerance']) ? (int) $config['tolerance'] : 300;
        $algorithm = is_string($config['algorithm'] ?? null) && $config['algorithm'] !== ''
            ? $config['algorithm']
            : 'sha256';
        $prefix = is_string($config['signature_prefix'] ?? null) ? $config['signature_prefix'] : 'sha256=';
        $prefixOptional = (bool) ($config['prefix_optional'] ?? true);
        $signWithTimestamp = (bool) ($config['sign_with_timestamp'] ?? false);

        $timestamp = $this->verifyTimestamp($request, $timestampHeader, $requireTimestamp, $tolerance);

        $rawSignature = $request->header($signatureHeader);
        if (! is_string($rawSignature) || trim($rawSignature) === '') {
            throw InvalidWebhookSignatureException::missingSignature($signatureHeader);
        }

        $provided = trim($rawSignature);

        if ($prefix !== '') {
            if (str_starts_with(strtolower($provided), strtolower($prefix))) {
                $provided = substr($provided, strlen($prefix));
            } elseif (! $prefixOptional) {
                throw InvalidWebhookSignatureException::malformedHeader($signatureHeader);
            }
        }

        if ($provided === '') {
            throw InvalidWebhookSignatureException::malformedHeader($signatureHeader);
        }

        $payload = $signWithTimestamp && $timestamp !== null
            ? $timestamp . '.' . $request->getContent()
            : $request->getContent();

        $expected = hash_hmac($algorithm, $payload, $secret);

        if (! hash_equals($expected, strtolower($provided))) {
            throw InvalidWebhookSignatureException::invalidSignature();
        }
    }

    private function verifyTimestamp(
        Request $request,
        ?string $timestampHeader,
        bool $requireTimestamp,
        int $tolerance,
    ): ?int {
        if ($timestampHeader === null) {
            return null;
        }

        $rawTimestamp = $request->header($timestampHeader);
        if (! is_string($rawTimestamp) || trim($rawTimestamp) === '') {
            if ($requireTimestamp) {
                throw InvalidWebhookSignatureException::missingTimestamp($timestampHeader);
            }

            return null;
        }

        $rawTimestamp = trim($rawTimestamp);
        if (ctype_digit($rawTimestamp)) {
            $timestamp = (int) $rawTimestamp;
        } else {
            try {
                $timestamp = CarbonImmutable::parse($rawTimestamp)->getTimestamp();
            } catch (Throwable) {
                throw InvalidWebhookSignatureException::malformedTimestamp($timestampHeader);
            }
        }

        $now = CarbonImmutable::now()->getTimestamp();
        if ($tolerance > 0 && abs($now - $timestamp) > $tolerance) {
            throw InvalidWebhookSignatureException::expiredTimestamp($timestamp, $tolerance);
        }

        return $timestamp;
    }
}
