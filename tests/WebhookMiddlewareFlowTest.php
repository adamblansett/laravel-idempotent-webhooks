<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookHandler;
use AdamBlansett\IdempotentWebhooks\Data\VerifiedWebhook;
use AdamBlansett\IdempotentWebhooks\Events\WebhookReceived;
use AdamBlansett\IdempotentWebhooks\Events\WebhookReplayDetected;
use AdamBlansett\IdempotentWebhooks\Events\WebhookSignatureFailed;
use AdamBlansett\IdempotentWebhooks\Jobs\ProcessVerifiedWebhookJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

final class WebhookMiddlewareFlowTest extends TestCase
{
    public function test_idempotent_duplicate_stripe_event_returns_200_duplicate_dispatches_replay_detected_and_queues_job_once(): void
    {
        Queue::fake();
        Event::fake([WebhookReplayDetected::class]);

        $payload = ['id' => 'evt_dup_1', 'type' => 'invoice.paid', 'data' => ['amount' => 4900]];
        $rawBody = (string) json_encode($payload);
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $signatureHeader = $this->signStripePayload($rawBody, $timestamp);

        $firstResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $rawBody,
        );

        $firstResponse->assertStatus(202);
        $firstResponse->assertJson(['status' => 'accepted']);

        $secondResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $rawBody,
        );

        $secondResponse->assertStatus(200);
        $secondResponse->assertJson([
            'status' => 'duplicate',
            'provider' => 'stripe',
            'event_id' => 'evt_dup_1',
        ]);

        Queue::assertPushed(ProcessVerifiedWebhookJob::class, 1);
        Queue::assertPushedOn('webhooks', ProcessVerifiedWebhookJob::class);

        Event::assertDispatched(WebhookReplayDetected::class, static function (WebhookReplayDetected $event): bool {
            return $event->provider === 'stripe'
                && $event->eventId === 'evt_dup_1'
                && $event->eventType === 'invoice.paid';
        });
    }

    public function test_queued_mode_dispatches_job_with_verified_payload_onto_configured_queue(): void
    {
        $this->app['config']->set('idempotent-webhooks.queue.enabled', true);
        $this->app['config']->set('idempotent-webhooks.queue.name', 'billing-webhooks');

        Queue::fake();

        $payload = ['event' => ['id' => 'rc_evt_55', 'type' => 'INITIAL_PURCHASE']];
        $rawBody = (string) json_encode($payload);

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/revenuecat',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . self::REVENUECAT_SECRET,
            ],
            content: $rawBody,
        );

        $response->assertStatus(202);

        Queue::assertPushedOn('billing-webhooks', ProcessVerifiedWebhookJob::class, static function (ProcessVerifiedWebhookJob $job): bool {
            return $job->provider === 'revenuecat'
                && $job->eventId === 'rc_evt_55'
                && $job->eventType === 'INITIAL_PURCHASE'
                && ($job->payload['event']['id'] ?? null) === 'rc_evt_55';
        });
    }

    public function test_synchronous_mode_dispatches_webhook_received_event_and_marks_delivery_processed(): void
    {
        $this->app['config']->set('idempotent-webhooks.queue.enabled', false);
        Event::fake([WebhookReceived::class]);

        $payload = ['id' => 'evt_sync_1', 'type' => 'customer.subscription.created'];
        $rawBody = (string) json_encode($payload);
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $signatureHeader = $this->signStripePayload($rawBody, $timestamp);

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $rawBody,
        );

        $response->assertStatus(202);

        Event::assertDispatched(WebhookReceived::class, static function (WebhookReceived $event): bool {
            return $event->provider === 'stripe'
                && $event->eventId === 'evt_sync_1'
                && $event->eventType === 'customer.subscription.created'
                && ($event->payload['id'] ?? null) === 'evt_sync_1';
        });

        $delivery = DB::table('webhook_deliveries')
            ->where('provider', 'stripe')
            ->where('event_id', 'evt_sync_1')
            ->first();

        $this->assertNotNull($delivery);
        $this->assertSame('processed', $delivery->status);
        $this->assertNotNull($delivery->processed_at);
    }

    public function test_synchronous_mode_invokes_configured_custom_handler(): void
    {
        RecordingWebhookHandler::$received = [];
        $this->app['config']->set('idempotent-webhooks.queue.enabled', false);
        $this->app['config']->set('idempotent-webhooks.providers.default.handler', RecordingWebhookHandler::class);

        $payload = ['id' => 'evt_handler_1', 'type' => 'order.paid', 'total' => 2500];
        $rawBody = (string) json_encode($payload);
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $signature = $this->signHmacPayload($rawBody, self::DEFAULT_HMAC_SECRET, 'sha256=');

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/custom',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            ],
            content: $rawBody,
        );

        $response->assertStatus(202);
        $this->assertCount(1, RecordingWebhookHandler::$received);
        $this->assertSame('default', RecordingWebhookHandler::$received[0]->provider);
        $this->assertSame('evt_handler_1', RecordingWebhookHandler::$received[0]->eventId);
        $this->assertSame(2500, RecordingWebhookHandler::$received[0]->payload['total']);
    }

    public function test_invalid_signature_returns_401_dispatches_webhook_signature_failed_and_does_not_queue(): void
    {
        Queue::fake();
        Event::fake([WebhookSignatureFailed::class, WebhookReceived::class]);

        $rawBody = (string) json_encode(['id' => 'evt_bad_sig', 'type' => 'invoice.paid']);
        $timestamp = CarbonImmutable::now()->getTimestamp();

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1=" . str_repeat('f', 64),
            ],
            content: $rawBody,
        );

        $response->assertStatus(401);
        $response->assertJson([
            'status' => 'rejected',
            'error' => 'invalid_signature',
        ]);

        Queue::assertNothingPushed();
        Event::assertNotDispatched(WebhookReceived::class);
        Event::assertDispatched(WebhookSignatureFailed::class, static function (WebhookSignatureFailed $event): bool {
            return $event->provider === 'stripe' && $event->reason === 'invalid_signature';
        });
        $this->assertSame(0, DB::table('webhook_deliveries')->count());
    }

    public function test_expired_timestamp_returns_401_and_dispatches_webhook_signature_failed(): void
    {
        Queue::fake();
        Event::fake([WebhookSignatureFailed::class]);

        $rawBody = (string) json_encode(['id' => 'evt_old_ts', 'type' => 'invoice.paid']);
        $expiredTimestamp = CarbonImmutable::now()->getTimestamp() - 900;
        $signatureHeader = $this->signStripePayload($rawBody, $expiredTimestamp);

        $response = $this->call(
            method: 'POST',
            uri: '/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $rawBody,
        );

        $response->assertStatus(401);
        $response->assertJson([
            'status' => 'rejected',
            'error' => 'expired_timestamp',
        ]);

        Queue::assertNothingPushed();
        Event::assertDispatched(WebhookSignatureFailed::class, static function (WebhookSignatureFailed $event): bool {
            return $event->provider === 'stripe' && $event->reason === 'expired_timestamp';
        });
    }

    public function test_github_webhook_end_to_end_verifies_deduplicates_and_tracks_delivery_id(): void
    {
        $this->app['config']->set('idempotent-webhooks.queue.enabled', false);
        Event::fake([WebhookReceived::class, WebhookReplayDetected::class, WebhookSignatureFailed::class]);

        $payload = [
            'ref' => 'refs/heads/main',
            'repository' => ['full_name' => 'adamblansett/laravel-idempotent-webhooks'],
        ];
        $rawBody = (string) json_encode($payload);
        $signature = $this->signGitHubPayload($rawBody);

        $firstResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/github',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
                'HTTP_X_GITHUB_DELIVERY' => 'gh-delivery-e2e-1',
                'HTTP_X_GITHUB_EVENT' => 'push',
            ],
            content: $rawBody,
        );

        $firstResponse->assertStatus(202);
        $firstResponse->assertJson(['status' => 'accepted']);

        $secondResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/github',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
                'HTTP_X_GITHUB_DELIVERY' => 'gh-delivery-e2e-1',
                'HTTP_X_GITHUB_EVENT' => 'push',
            ],
            content: $rawBody,
        );

        $secondResponse->assertStatus(200);
        $secondResponse->assertJson([
            'status' => 'duplicate',
            'provider' => 'github',
            'event_id' => 'gh-delivery-e2e-1',
        ]);

        Event::assertDispatched(WebhookReceived::class, static function (WebhookReceived $event): bool {
            return $event->provider === 'github'
                && $event->eventId === 'gh-delivery-e2e-1'
                && $event->eventType === 'push';
        });

        Event::assertDispatched(WebhookReplayDetected::class, static function (WebhookReplayDetected $event): bool {
            return $event->provider === 'github'
                && $event->eventId === 'gh-delivery-e2e-1';
        });

        $delivery = DB::table('webhook_deliveries')
            ->where('provider', 'github')
            ->where('event_id', 'gh-delivery-e2e-1')
            ->first();

        $this->assertNotNull($delivery);
        $this->assertSame('processed', $delivery->status);
        $this->assertSame('push', $delivery->event_type);
    }

    public function test_revenuecat_webhook_end_to_end_verifies_bearer_and_raw_secret_and_deduplicates(): void
    {
        $this->app['config']->set('idempotent-webhooks.queue.enabled', false);
        Event::fake([WebhookReceived::class, WebhookReplayDetected::class, WebhookSignatureFailed::class]);

        $payload = [
            'api_version' => '1.0',
            'event' => [
                'id' => 'rc_e2e_evt_1',
                'type' => 'RENEWAL',
                'app_user_id' => 'user_42',
            ],
        ];
        $rawBody = (string) json_encode($payload);

        $rejectedResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/revenuecat',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer invalid_token',
            ],
            content: $rawBody,
        );
        $rejectedResponse->assertStatus(401);
        $rejectedResponse->assertJson(['status' => 'rejected', 'error' => 'invalid_signature']);

        $firstResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/revenuecat',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . self::REVENUECAT_SECRET,
            ],
            content: $rawBody,
        );
        $firstResponse->assertStatus(202);

        $duplicateWithRawSecret = $this->call(
            method: 'POST',
            uri: '/webhooks/revenuecat',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => self::REVENUECAT_SECRET,
            ],
            content: $rawBody,
        );
        $duplicateWithRawSecret->assertStatus(200);
        $duplicateWithRawSecret->assertJson([
            'status' => 'duplicate',
            'provider' => 'revenuecat',
            'event_id' => 'rc_e2e_evt_1',
        ]);

        Event::assertDispatched(WebhookSignatureFailed::class, static function (WebhookSignatureFailed $event): bool {
            return $event->provider === 'revenuecat' && $event->reason === 'invalid_signature';
        });

        Event::assertDispatched(WebhookReceived::class, static function (WebhookReceived $event): bool {
            return $event->provider === 'revenuecat'
                && $event->eventId === 'rc_e2e_evt_1'
                && $event->eventType === 'RENEWAL';
        });

        Event::assertDispatched(WebhookReplayDetected::class, static function (WebhookReplayDetected $event): bool {
            return $event->provider === 'revenuecat'
                && $event->eventId === 'rc_e2e_evt_1';
        });

        $delivery = DB::table('webhook_deliveries')
            ->where('provider', 'revenuecat')
            ->where('event_id', 'rc_e2e_evt_1')
            ->first();

        $this->assertNotNull($delivery);
        $this->assertSame('processed', $delivery->status);
        $this->assertStringNotContainsString(self::REVENUECAT_SECRET, (string) $delivery->headers);
    }
}

final class RecordingWebhookHandler implements WebhookHandler
{
    /** @var list<VerifiedWebhook> */
    public static array $received = [];

    public function handle(VerifiedWebhook $webhook): void
    {
        self::$received[] = $webhook;
    }
}
