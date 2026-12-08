<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use AdamBlansett\IdempotentWebhooks\Verifiers\HmacSignatureVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class HmacSignatureVerifierTest extends TestCase
{
    public function test_accepts_generic_hmac_signature_with_sha256_prefix(): void
    {
        $verifier = new HmacSignatureVerifier();
        $body = '{"id":"evt_hmac_1","type":"order.completed"}';
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $sig = $this->signHmacPayload($body, self::DEFAULT_HMAC_SECRET, 'sha256=');

        $request = Request::create('/webhooks/custom', 'POST', [], [], [], [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        ], $body);

        $verifier->verify($request, [
            'secret' => self::DEFAULT_HMAC_SECRET,
        ]);

        $this->assertTrue(true);
    }

    public function test_accepts_raw_hex_hmac_signature_without_prefix(): void
    {
        $verifier = new HmacSignatureVerifier();
        $body = '{"id":"evt_hmac_raw","type":"user.updated"}';
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $sig = $this->signHmacPayload($body, self::DEFAULT_HMAC_SECRET, '');

        $request = Request::create('/webhooks/custom', 'POST', [], [], [], [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        ], $body);

        $verifier->verify($request, [
            'secret' => self::DEFAULT_HMAC_SECRET,
            'signature_prefix' => 'sha256=',
            'prefix_optional' => true,
        ]);

        $this->assertTrue(true);
    }

    public function test_accepts_revenuecat_hmac_with_custom_header_and_optional_timestamp(): void
    {
        $verifier = new HmacSignatureVerifier();
        $body = '{"event":{"id":"rc_evt_100","type":"INITIAL_PURCHASE"}}';
        $sig = $this->signHmacPayload($body, self::REVENUECAT_SECRET, 'sha256=');

        $request = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [
            'HTTP_X_REVENUECAT_SIGNATURE' => $sig,
        ], $body);

        $verifier->verify($request, [
            'secret' => self::REVENUECAT_SECRET,
            'signature_header' => 'X-RevenueCat-Signature',
            'timestamp_header' => 'X-Webhook-Timestamp',
            'require_timestamp' => false,
        ]);

        $this->assertTrue(true);
    }

    public function test_rejects_tampered_hmac_signature_and_expired_timestamp(): void
    {
        $verifier = new HmacSignatureVerifier();
        $body = '{"id":"evt_hmac_bad"}';
        $now = CarbonImmutable::now()->getTimestamp();

        $tamperedRequest = Request::create('/webhooks/custom', 'POST', [], [], [], [
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=' . str_repeat('0', 64),
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $now,
        ], $body);

        try {
            $verifier->verify($tamperedRequest, ['secret' => self::DEFAULT_HMAC_SECRET]);
            $this->fail('Expected invalid_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('invalid_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }

        $expiredTs = $now - 600;
        $sig = $this->signHmacPayload($body, self::DEFAULT_HMAC_SECRET, 'sha256=', $expiredTs, true);
        $expiredRequest = Request::create('/webhooks/custom', 'POST', [], [], [], [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $expiredTs,
        ], $body);

        try {
            $verifier->verify($expiredRequest, [
                'secret' => self::DEFAULT_HMAC_SECRET,
                'sign_with_timestamp' => true,
                'tolerance' => 300,
            ]);
            $this->fail('Expected expired_timestamp exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('expired_timestamp', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }
    }

    public function test_rejects_missing_required_timestamp_header(): void
    {
        $verifier = new HmacSignatureVerifier();
        $body = '{"id":"evt_hmac_no_ts"}';
        $sig = $this->signHmacPayload($body, self::DEFAULT_HMAC_SECRET);

        $request = Request::create('/webhooks/custom', 'POST', [], [], [], [
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
        ], $body);

        try {
            $verifier->verify($request, [
                'secret' => self::DEFAULT_HMAC_SECRET,
                'timestamp_header' => 'X-Webhook-Timestamp',
                'require_timestamp' => true,
            ]);
            $this->fail('Expected missing_timestamp exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('missing_timestamp', $e->reason);
            $this->assertSame(400, $e->statusCode);
        }
    }
}
