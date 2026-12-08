<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\IdempotentWebhooksServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const STRIPE_SECRET = 'whsec_test_stripe_secret_key';
    protected const GITHUB_SECRET = 'gh_whsec_test_secret_key';
    protected const REVENUECAT_SECRET = 'rc_whsec_test_secret_key';
    protected const DEFAULT_HMAC_SECRET = 'generic_hmac_test_secret';

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1760000000));

        Schema::dropIfExists('webhook_deliveries');
        $migration = require __DIR__ . '/../database/migrations/create_webhook_deliveries_table.php.stub';
        $migration->up();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            IdempotentWebhooksServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('cache.default', 'array');

        $app['config']->set('idempotent-webhooks.providers.stripe.secret', self::STRIPE_SECRET);
        $app['config']->set('idempotent-webhooks.providers.github.secret', self::GITHUB_SECRET);
        $app['config']->set('idempotent-webhooks.providers.revenuecat.secret', self::REVENUECAT_SECRET);
        $app['config']->set('idempotent-webhooks.providers.default.secret', self::DEFAULT_HMAC_SECRET);
    }

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void
    {
        $router->post('/webhooks/stripe', static function (): JsonResponse {
            return response()->json(['status' => 'accepted'], 202);
        })->middleware('webhook.idempotent:stripe');

        $router->post('/webhooks/github', static function (): JsonResponse {
            return response()->json(['status' => 'accepted'], 202);
        })->middleware('webhook.idempotent:github');

        $router->post('/webhooks/revenuecat', static function (): JsonResponse {
            return response()->json(['status' => 'accepted'], 202);
        })->middleware('webhook.idempotent:revenuecat');

        $router->post('/webhooks/custom', static function (): JsonResponse {
            return response()->json(['status' => 'accepted'], 202);
        })->middleware('webhook.idempotent:default');
    }

    protected function signStripePayload(string $rawBody, int $timestamp, string $secret = self::STRIPE_SECRET): string
    {
        $sig = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        return "t={$timestamp},v1={$sig}";
    }

    protected function signHmacPayload(
        string $rawBody,
        string $secret = self::DEFAULT_HMAC_SECRET,
        string $prefix = 'sha256=',
        ?int $timestamp = null,
        bool $signWithTimestamp = false,
    ): string {
        $signed = $signWithTimestamp && $timestamp !== null
            ? "{$timestamp}.{$rawBody}"
            : $rawBody;

        return $prefix . hash_hmac('sha256', $signed, $secret);
    }

    protected function signGitHubPayload(string $rawBody, string $secret = self::GITHUB_SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    }
}
