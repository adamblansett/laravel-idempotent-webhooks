# `adamblansett/laravel-idempotent-webhooks`

Signature verification, replay-window enforcement, atomic idempotency deduplication, and queued processing middleware for Laravel 11 & 12 webhooks.

> **Important Webhook Reliability Disclaimer (Verify Signatures & Side Effects):**
> `laravel-idempotent-webhooks` is an open-source webhook middleware library provided **"as is"**, without warranty of any kind, under the MIT License. Verify HMAC/signature secrets, replay windows, and idempotency key scoping in staging to avoid duplicate side effects, missed events, or unintended external traffic.
> **AI & Automated Output Notice:** AI models and automated tools can make mistakes—outputs may be inaccurate, incomplete, outdated, or hallucinated and do not constitute financial, investment, accounting, tax, legal, or other professional advice. Always verify results independently with a qualified professional before acting or relying on them.
> **No Liability (Use at Your Own Risk):** Neither the author nor any contributors shall be held liable for any direct, indirect, incidental, consequential, financial, or other damages, losses, penalties, or decisions arising from the use of or reliance on this software or its outputs.

---

## Installation

```bash
composer require adamblansett/laravel-idempotent-webhooks
```

Publish the configuration and migration:

```bash
php artisan vendor:publish --tag=idempotent-webhooks-config
php artisan vendor:publish --tag=idempotent-webhooks-migrations
php artisan migrate
```

---

## Quickstart

### 1. Configure Provider Secrets (`.env`)

```dotenv
STRIPE_WEBHOOK_SECRET=whsec_...
GITHUB_WEBHOOK_SECRET=gh_whsec_...
REVENUECAT_WEBHOOK_SECRET=rc_whsec_...
WEBHOOK_SECRET=shared_hmac_secret
```

### 2. Attach Middleware to Webhook Routes (`routes/api.php` or `routes/web.php`)

```php
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/stripe', function (): JsonResponse {
    return response()->json(['status' => 'accepted'], 202);
})->middleware('webhook.idempotent:stripe');

Route::post('/webhooks/github', function (): JsonResponse {
    return response()->json(['status' => 'accepted'], 202);
})->middleware('webhook.idempotent:github');

Route::post('/webhooks/revenuecat', function (): JsonResponse {
    return response()->json(['status' => 'accepted'], 202);
})->middleware('webhook.idempotent:revenuecat');

Route::post('/webhooks/custom', function (): JsonResponse {
    return response()->json(['status' => 'accepted'], 202);
})->middleware('webhook.idempotent:default');
```

> **Note:** Remember to exclude webhook endpoints from CSRF verification (`bootstrap/app.php` -> `$middleware->validateCsrfTokens(except: ['webhooks/*'])`).

---

## How It Works

1. **Signature & Replay-Window Verification (`WebhookSignatureVerifier`):**
   - **`StripeSignatureVerifier`:** Parses `Stripe-Signature` (`t=...,v1=...`), validates the timestamp tolerance window (default `300s`), and verifies HMAC-SHA256 signatures in constant time via `hash_equals` (including key-rotation multi-`v1` headers).
   - **`GitHubSignatureVerifier`:** Verifies `X-Hub-Signature-256` (`sha256=<hex>`) in constant time via `hash_equals`, extracts `X-GitHub-Delivery` as the idempotency event ID (falling back to payload IDs), and captures `X-GitHub-Event` as the event type.
   - **`RevenueCatSignatureVerifier`:** Verifies `Authorization: Bearer <secret>` (or raw shared secret) in constant time via `hash_equals` and extracts `event.id` / `event.type` from the JSON payload.
   - **`HmacSignatureVerifier`:** Verifies configurable signature/timestamp headers (e.g. `X-Webhook-Signature`, `X-Webhook-Timestamp`), optional `sha256=` prefixes, optional `timestamp.payload` signing, and replay tolerance windows.
   - Rejected requests immediately return `401` / `400` JSON and dispatch `WebhookSignatureFailed`.
2. **Atomic Deduplication (`IdempotencyStore`):**
   - Atomically inserts `(provider, event_id)` into the `webhook_deliveries` table protected by a `UNIQUE (provider, event_id)` constraint, or falls back to atomic cache locks (`Cache::lock` / `Cache::add`) when configured or before migrations exist.
   - Duplicate deliveries return `200 OK` with `{"status": "duplicate", "provider": "...", "event_id": "..."}` and dispatch `WebhookReplayDetected` without re-queuing or re-executing handlers.
3. **Queued or Synchronous Processing (`ProcessVerifiedWebhookJob`):**
   - By default, dispatches `ProcessVerifiedWebhookJob` onto the configured queue (`idempotent-webhooks.queue.name`, default `'webhooks'`).
   - Invokes the provider's configured `WebhookHandler` (or `default_handler`), dispatches `WebhookReceived`, and updates the delivery status via `markProcessed()` or `markFailed()`.

---

## Provider Configuration (`config/idempotent-webhooks.php`)

```php
'providers' => [
    'stripe' => [
        'verifier' => \AdamBlansett\IdempotentWebhooks\Verifiers\StripeSignatureVerifier::class,
        'secret' => env('STRIPE_WEBHOOK_SECRET'),
        'signature_header' => 'Stripe-Signature',
        'tolerance' => 300,
        'event_id_path' => 'id',
        'event_type_path' => 'type',
        'handler' => \App\Webhooks\StripeWebhookHandler::class,
    ],

    'github' => [
        'verifier' => \AdamBlansett\IdempotentWebhooks\Verifiers\GitHubSignatureVerifier::class,
        'secret' => env('GITHUB_WEBHOOK_SECRET'),
        'signature_header' => 'X-Hub-Signature-256',
        'event_id_header' => 'X-GitHub-Delivery',
        'event_id_path' => 'id',
        'event_type_header' => 'X-GitHub-Event',
        'event_type_path' => 'action',
        'handler' => \App\Webhooks\GitHubWebhookHandler::class,
    ],

    'revenuecat' => [
        'verifier' => \AdamBlansett\IdempotentWebhooks\Verifiers\RevenueCatSignatureVerifier::class,
        'secret' => env('REVENUECAT_WEBHOOK_SECRET'),
        'signature_header' => 'Authorization',
        'event_id_path' => 'event.id',
        'event_type_path' => 'event.type',
        'event_id_header' => null,
        'handler' => \App\Webhooks\RevenueCatWebhookHandler::class,
    ],
],
```

---

## Pruning Old Deliveries (`webhooks:prune`)

Keep the `webhook_deliveries` table bounded with the built-in `webhooks:prune` Artisan command:

```bash
# Preview how many records older than 30 days would be deleted
php artisan webhooks:prune --days=30 --dry-run

# Delete records older than 30 days and emit machine-readable JSON
php artisan webhooks:prune --days=30 --json
```

### Laravel Scheduler (`routes/console.php`)

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('webhooks:prune --days=30')->daily();
```

---

## Handling Verified Webhooks & Events

### Option A: Listen for `WebhookReceived`

```php
use AdamBlansett\IdempotentWebhooks\Events\WebhookReceived;
use AdamBlansett\IdempotentWebhooks\Events\WebhookReplayDetected;
use AdamBlansett\IdempotentWebhooks\Events\WebhookSignatureFailed;
use Illuminate\Support\Facades\Event;

Event::listen(WebhookReceived::class, function (WebhookReceived $event): void {
    // Handle verified, deduplicated webhook payload
    logger()->info("Processed {$event->provider} webhook", [
        'event_id' => $event->eventId,
        'event_type' => $event->eventType,
    ]);
});

Event::listen(WebhookReplayDetected::class, function (WebhookReplayDetected $event): void {
    logger()->notice('Duplicate webhook replay suppressed', [
        'provider' => $event->provider,
        'event_id' => $event->eventId,
    ]);
});

Event::listen(WebhookSignatureFailed::class, function (WebhookSignatureFailed $event): void {
    logger()->warning('Webhook signature verification failed', [
        'provider' => $event->provider,
        'reason' => $event->reason,
        'ip' => $event->ipAddress,
    ]);
});
```

### Option B: Implement `WebhookHandler`

```php
use AdamBlansett\IdempotentWebhooks\Contracts\WebhookHandler;
use AdamBlansett\IdempotentWebhooks\Data\VerifiedWebhook;

final class StripeWebhookHandler implements WebhookHandler
{
    public function handle(VerifiedWebhook $webhook): void
    {
        match ($webhook->eventType) {
            'invoice.paid' => $this->handleInvoicePaid($webhook->payload),
            default => null,
        };
    }
}
```

---

## Related Packages

- [`webhook-reliability-workbench`](https://github.com/adamblansett/webhook-reliability-workbench) — End-to-end webhook signature, replay, and delivery reliability testing workbench.
- [`laravel-queue-dlq-guard`](https://github.com/adamblansett/laravel-queue-dlq-guard) — Dead-letter queue (DLQ) inspection, poison-message quarantine, rate-limited safe replay, and failure-spike alerting for Laravel queues.

---

## License

MIT © 2026 [Adam Blansett](https://github.com/adamblansett)
