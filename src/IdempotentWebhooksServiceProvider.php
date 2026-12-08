<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks;

use AdamBlansett\IdempotentWebhooks\Console\Commands\PruneWebhooksCommand;
use AdamBlansett\IdempotentWebhooks\Http\Middleware\VerifyIdempotentWebhook;
use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use AdamBlansett\IdempotentWebhooks\Verifiers\GitHubSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\HmacSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\RevenueCatSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Verifiers\StripeSignatureVerifier;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class IdempotentWebhooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/idempotent-webhooks.php', 'idempotent-webhooks');

        $this->app->singleton(StripeSignatureVerifier::class);
        $this->app->singleton(HmacSignatureVerifier::class);
        $this->app->singleton(GitHubSignatureVerifier::class);
        $this->app->singleton(RevenueCatSignatureVerifier::class);

        $this->app->singleton(IdempotencyStore::class, function ($app): IdempotencyStore {
            /** @var array<string, mixed> $storeConfig */
            $storeConfig = $app['config']->get('idempotent-webhooks.store', []);
            $cache = $app->bound(CacheFactory::class) ? $app->make(CacheFactory::class) : null;

            return new IdempotencyStore(
                db: $app->make(DatabaseManager::class),
                cache: $cache,
                config: is_array($storeConfig) ? $storeConfig : [],
            );
        });

        $this->app->bind(VerifyIdempotentWebhook::class, function ($app): VerifyIdempotentWebhook {
            return new VerifyIdempotentWebhook(
                container: $app,
                config: $app->make(ConfigRepository::class),
                store: $app->make(IdempotencyStore::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->bound(Router::class)) {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            $router->aliasMiddleware('webhook.idempotent', VerifyIdempotentWebhook::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneWebhooksCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/idempotent-webhooks.php' => config_path('idempotent-webhooks.php'),
            ], 'idempotent-webhooks-config');

            $this->publishes([
                __DIR__ . '/../database/migrations/create_webhook_deliveries_table.php.stub' => database_path(
                    'migrations/' . date('Y_m_d_His') . '_create_webhook_deliveries_table.php'
                ),
            ], 'idempotent-webhooks-migrations');
        }
    }
}
