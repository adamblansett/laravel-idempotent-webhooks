<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use AdamBlansett\IdempotentWebhooks\Verifiers\GitHubSignatureVerifier;
use Illuminate\Http\Request;

final class GitHubSignatureVerifierTest extends TestCase
{
    public function test_accepts_valid_github_sha256_signature(): void
    {
        $verifier = new GitHubSignatureVerifier();
        $body = '{"ref":"refs/heads/main","repository":{"full_name":"adamblansett/laravel-idempotent-webhooks"}}';
        $sig = $this->signGitHubPayload($body);

        $request = Request::create('/webhooks/github', 'POST', [], [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
            'HTTP_X_GITHUB_DELIVERY' => '72d3162e-cc78-11e3-81ab-4c9367dc0958',
        ], $body);

        $verifier->verify($request, [
            'secret' => self::GITHUB_SECRET,
        ]);

        $this->assertTrue(true);
    }

    public function test_rejects_missing_or_malformed_github_signature_header(): void
    {
        $verifier = new GitHubSignatureVerifier();
        $body = '{"action":"opened"}';

        $missingRequest = Request::create('/webhooks/github', 'POST', [], [], [], [], $body);
        try {
            $verifier->verify($missingRequest, ['secret' => self::GITHUB_SECRET]);
            $this->fail('Expected missing_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('missing_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }

        $missingPrefixRequest = Request::create('/webhooks/github', 'POST', [], [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => hash_hmac('sha256', $body, self::GITHUB_SECRET),
        ], $body);
        try {
            $verifier->verify($missingPrefixRequest, ['secret' => self::GITHUB_SECRET]);
            $this->fail('Expected malformed_signature_header exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('malformed_signature_header', $e->reason);
            $this->assertSame(400, $e->statusCode);
        }

        $nonHexRequest = Request::create('/webhooks/github', 'POST', [], [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=not-valid-hex!',
        ], $body);
        try {
            $verifier->verify($nonHexRequest, ['secret' => self::GITHUB_SECRET]);
            $this->fail('Expected malformed_signature_header exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('malformed_signature_header', $e->reason);
            $this->assertSame(400, $e->statusCode);
        }
    }

    public function test_rejects_tampered_github_signature(): void
    {
        $verifier = new GitHubSignatureVerifier();
        $originalBody = '{"action":"opened","issue":{"number":42}}';
        $tamperedBody = '{"action":"opened","issue":{"number":99}}';
        $sig = $this->signGitHubPayload($originalBody);

        $request = Request::create('/webhooks/github', 'POST', [], [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $tamperedBody);

        try {
            $verifier->verify($request, ['secret' => self::GITHUB_SECRET]);
            $this->fail('Expected invalid_signature exception.');
        } catch (InvalidWebhookSignatureException $e) {
            $this->assertSame('invalid_signature', $e->reason);
            $this->assertSame(401, $e->statusCode);
        }
    }

    public function test_extracts_github_delivery_header_and_falls_back_to_payload_id(): void
    {
        $verifier = new GitHubSignatureVerifier();

        $headerRequest = Request::create('/webhooks/github', 'POST', [], [], [], [
            'HTTP_X_GITHUB_DELIVERY' => 'gh-delivery-uuid-123',
        ], '{"id":"payload-fallback-id"}');

        $this->assertSame('gh-delivery-uuid-123', $verifier->extractEventId($headerRequest));

        $fallbackRequest = Request::create('/webhooks/github', 'POST', [], [], [], [], '{"id":"payload-fallback-id"}');
        $this->assertSame('payload-fallback-id', $verifier->extractEventId($fallbackRequest));

        $emptyRequest = Request::create('/webhooks/github', 'POST', [], [], [], [], '{"action":"ping"}');
        $this->assertNull($verifier->extractEventId($emptyRequest));
    }
}
