<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use AdamBlansett\IdempotentWebhooks\Verifiers\StripeSignatureVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class StripeSignatureVerifierTest extends TestCase
{
    public function test_accepts_valid_stripe_signature_within_tolerance(): void
    {
        $verifier = new StripeSignatureVerifier();
        $body = '{"id":"evt_stripe_1","type":"invoice.paid"}';
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $header = $this->signStripePayload($body, $timestamp);

        $request = Request::create('/webhooks/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $header,
        ], $body);

        $verifier->verify($request, [
            'secret' => self::STRIPE_SECRET,
            'tolerance' => 300,
        ]);

        $this->assertTrue(true);
    }

    public function test_accepts_rotated_multiple_v1_signatures(): void
    {
        $verifier = new StripeSignatureVerifier();
        $body = '{"id":"evt_stripe_rotated","type":"charge.succeeded"}';
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $validSig = hash_hmac('sha256', "{$timestamp}.{$body}", self::STRIPE_SECRET);
        $oldSig = str_repeat('a', 64);

        $request = Request::create('/webhooks/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$oldSig},v1={$validSig}",
        ], $body);

        $verifier->verify($request, [
            'secret' => self::STRIPE_SECRET,
            'tolerance' => 300,
        ]);

        $this->assertTrue(true);
    }

    public function test_rejects_tampered_stripe_signature(): void
    {
        $verifier = new StripeSignatureVerifier();
        $originalBody = '{"id":"evt_stripe_2","type":"invoice.paid","amount":1000}';
        $tamperedBody = '{"id":"evt_stripe_2","type":"invoice.paid","amount":999999}';
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $header = $this->signStripePayload($originalBody, $timestamp);

        $request = Request::create('/webhooks/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $header,
        ], $tamperedBody);

        try {
            $verifier->verify($request, [
                'secret' => self::STRIPE_SECRET,
                'tolerance' => 300,
            ]);
            $this->fail('Expected InvalidWebhookSignatureException was not thrown.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('invalid_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }
    }

    public function test_rejects_expired_stripe_timestamp_replay(): void
    {
        $verifier = new StripeSignatureVerifier();
        $body = '{"id":"evt_stripe_expired","type":"invoice.paid"}';
        $expiredTimestamp = CarbonImmutable::now()->getTimestamp() - 301;
        $header = $this->signStripePayload($body, $expiredTimestamp);

        $request = Request::create('/webhooks/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $header,
        ], $body);

        try {
            $verifier->verify($request, [
                'secret' => self::STRIPE_SECRET,
                'tolerance' => 300,
            ]);
            $this->fail('Expected InvalidWebhookSignatureException was not thrown.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('expired_timestamp', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }
    }

    public function test_rejects_missing_or_malformed_stripe_signature_header(): void
    {
        $verifier = new StripeSignatureVerifier();
        $body = '{"id":"evt_stripe_malformed"}';

        $missingRequest = Request::create('/webhooks/stripe', 'POST', [], [], [], [], $body);
        try {
            $verifier->verify($missingRequest, ['secret' => self::STRIPE_SECRET]);
            $this->fail('Expected missing_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('missing_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }

        $malformedRequest = Request::create('/webhooks/stripe', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't=notanumber,v1=abc',
        ], $body);
        try {
            $verifier->verify($malformedRequest, ['secret' => self::STRIPE_SECRET]);
            $this->fail('Expected malformed_signature_header exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('malformed_signature_header', $e->reason);
            $this->assertSame(400, $e->statusCode);
        }
    }
}
