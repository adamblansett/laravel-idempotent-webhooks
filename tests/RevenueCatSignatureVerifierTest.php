<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use AdamBlansett\IdempotentWebhooks\Verifiers\RevenueCatSignatureVerifier;
use Illuminate\Http\Request;

final class RevenueCatSignatureVerifierTest extends TestCase
{
    public function test_accepts_bearer_authorization_token_and_raw_shared_secret(): void
    {
        $verifier = new RevenueCatSignatureVerifier();
        $body = '{"api_version":"1.0","event":{"id":"rc_evt_1","type":"INITIAL_PURCHASE"}}';

        $bearerRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::REVENUECAT_SECRET,
        ], $body);

        $verifier->verify($bearerRequest, ['secret' => self::REVENUECAT_SECRET]);

        $rawRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => self::REVENUECAT_SECRET,
        ], $body);

        $verifier->verify($rawRequest, ['secret' => self::REVENUECAT_SECRET]);

        $this->assertTrue(true);
    }

    public function test_rejects_missing_malformed_or_invalid_revenuecat_authorization_header(): void
    {
        $verifier = new RevenueCatSignatureVerifier();
        $body = '{"event":{"id":"rc_evt_2","type":"RENEWAL"}}';

        $missingRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [], $body);
        try {
            $verifier->verify($missingRequest, ['secret' => self::REVENUECAT_SECRET]);
            $this->fail('Expected missing_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('missing_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }

        $emptyBearerRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer   ',
        ], $body);
        try {
            $verifier->verify($emptyBearerRequest, ['secret' => self::REVENUECAT_SECRET]);
            $this->fail('Expected malformed_signature_header exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('malformed_signature_header', $e->reason);
            $this->assertSame(400, $e->statusCode);
        }

        $wrongSecretRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer wrong_secret_value',
        ], $body);
        try {
            $verifier->verify($wrongSecretRequest, ['secret' => self::REVENUECAT_SECRET]);
            $this->fail('Expected invalid_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('invalid_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }
    }

    public function test_extracts_event_id_from_revenuecat_json_payload(): void
    {
        $verifier = new RevenueCatSignatureVerifier();

        $request = Request::create(
            '/webhooks/revenuecat',
            'POST',
            [],
            [],
            [],
            [],
            '{"api_version":"1.0","event":{"id":"rc_evt_extract_99","type":"CANCELLATION"}}',
        );

        $this->assertSame('rc_evt_extract_99', $verifier->extractEventId($request));

        $missingRequest = Request::create('/webhooks/revenuecat', 'POST', [], [], [], [], '{"api_version":"1.0"}');
        $this->assertNull($verifier->extractEventId($missingRequest));
    }
}
