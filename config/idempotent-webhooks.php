<?php

declare(strict_types=1);

use AdamBlansett\IdempotentWebhooks\Verifiers\GitHubSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\HmacSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\RevenueCatSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\StripeSignatureVerifier;

return [
    /*
    |--------------------------------------------------------------------------
    | Idempotency Store
    |--------------------------------------------------------------------------
    |
    | Supported drivers: "database", "cache", "auto".
    | When "auto" is selected, the store uses the webhook_deliveries database
    | table and automatically falls back to cache locks if the table is
    | unavailable (e.g., before migrations are run).
    |
    */
    'store' => [
        'driver' => env('IDEMPOTENT_WEBHOOKS_STORE_DRIVER', 'auto'),
        'connection' => env('IDEMPOTENT_WEBHOOKS_DB_CONNECTION'),
        'table' => env('IDEMPOTENT_WEBHOOKS_TABLE', 'webhook_deliveries'),
        'cache_store' => env('IDEMPOTENT_WEBHOOKS_CACHE_STORE'),
        'cache_prefix' => 'idempotent_webhook:',
        'cache_ttl_seconds' => (int) env('IDEMPOTENT_WEBHOOKS_CACHE_TTL', 86400),
        'fallback_to_cache' => true,
        'store_payload' => true,
        'store_headers' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Dispatch
    |--------------------------------------------------------------------------
    |
    | When enabled, verified webhooks dispatch ProcessVerifiedWebhookJob onto
    | the configured queue connection and queue name. When disabled, the job
    | executes synchronously within the request lifecycle.
    |
    */
    'queue' => [
        'enabled' => (bool) env('IDEMPOTENT_WEBHOOKS_QUEUE_ENABLED', true),
        'connection' => env('IDEMPOTENT_WEBHOOKS_QUEUE_CONNECTION'),
        'name' => env('IDEMPOTENT_WEBHOOKS_QUEUE_NAME', 'webhooks'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Handler
    |--------------------------------------------------------------------------
    |
    | Optional invokable class or class with a handle() method to process
    | verified webhooks when a provider does not define its own handler.
    |
    */
    'default_handler' => null,

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Configure signature verifiers, secrets, tolerance windows (seconds),
    | header names, and payload key paths per provider route parameter:
    | Route::post('/webhooks/stripe', ...)->middleware('webhook.idempotent:stripe')
    |
    */
    'providers' => [
        'stripe' => [
            'verifier' => StripeSignatureVerifier::class,
            'secret' => env('STRIPE_WEBHOOK_SECRET'),
            'signature_header' => 'Stripe-Signature',
            'tolerance' => 300,
            'event_id_path' => 'id',
            'event_type_path' => 'type',
            'event_id_header' => null,
            'handler' => null,
        ],

        'github' => [
            'verifier' => GitHubSignatureVerifier::class,
            'secret' => env('GITHUB_WEBHOOK_SECRET'),
            'signature_header' => 'X-Hub-Signature-256',
            'event_id_header' => 'X-GitHub-Delivery',
            'event_id_path' => 'id',
            'event_type_header' => 'X-GitHub-Event',
            'event_type_path' => 'action',
            'handler' => null,
        ],

        'revenuecat' => [
            'verifier' => RevenueCatSignatureVerifier::class,
            'secret' => env('REVENUECAT_WEBHOOK_SECRET'),
            'signature_header' => 'Authorization',
            'event_id_path' => 'event.id',
            'event_type_path' => 'event.type',
            'event_id_header' => null,
            'handler' => null,
        ],

        'default' => [
            'verifier' => HmacSignatureVerifier::class,
            'secret' => env('WEBHOOK_SECRET'),
            'signature_header' => 'X-Webhook-Signature',
            'timestamp_header' => 'X-Webhook-Timestamp',
            'require_timestamp' => true,
            'tolerance' => 300,
            'algorithm' => 'sha256',
            'signature_prefix' => 'sha256=',
            'prefix_optional' => true,
            'sign_with_timestamp' => false,
            'event_id_path' => 'id',
            'event_type_path' => 'type',
            'event_id_header' => 'X-Webhook-Id',
            'handler' => null,
        ],
    ],
];
