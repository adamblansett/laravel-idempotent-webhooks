<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class IdempotencyStoreTest extends TestCase
{
    public function test_database_store_claims_once_and_rejects_duplicate_event_id(): void
    {
        $store = $this->app->make(IdempotencyStore::class);

        $first = $store->claim('stripe', 'evt_db_1', 'invoice.paid', ['id' => 'evt_db_1']);
        $second = $store->claim('stripe', 'evt_db_1', 'invoice.paid', ['id' => 'evt_db_1']);

        $this->assertTrue($first->acquired);
        $this->assertSame('database', $first->driver);
        $this->assertNotNull($first->deliveryId);

        $this->assertFalse($second->acquired);
        $this->assertSame($first->deliveryId, $second->deliveryId);
        $this->assertSame(1, DB::table('webhook_deliveries')->where('provider', 'stripe')->where('event_id', 'evt_db_1')->count());
    }

    public function test_database_store_isolates_identical_event_ids_across_providers(): void
    {
        $store = $this->app->make(IdempotencyStore::class);

        $stripeClaim = $store->claim('stripe', 'evt_shared_1', 'payment');
        $rcClaim = $store->claim('revenuecat', 'evt_shared_1', 'INITIAL_PURCHASE');

        $this->assertTrue($stripeClaim->acquired);
        $this->assertTrue($rcClaim->acquired);
        $this->assertNotSame($stripeClaim->deliveryId, $rcClaim->deliveryId);
        $this->assertSame(2, DB::table('webhook_deliveries')->where('event_id', 'evt_shared_1')->count());
    }

    public function test_marks_delivery_processed_and_failed_with_error_message(): void
    {
        $store = $this->app->make(IdempotencyStore::class);

        $store->claim('stripe', 'evt_ok', 'invoice.paid');
        $store->markProcessed('stripe', 'evt_ok');

        $okRow = $store->find('stripe', 'evt_ok');
        $this->assertNotNull($okRow);
        $this->assertSame('processed', $okRow['status']);
        $this->assertNotNull($okRow['processed_at']);

        $store->claim('stripe', 'evt_err', 'invoice.payment_failed');
        $store->markFailed('stripe', 'evt_err', 'Downstream billing timeout');

        $errRow = $store->find('stripe', 'evt_err');
        $this->assertNotNull($errRow);
        $this->assertSame('failed', $errRow['status']);
        $this->assertSame('Downstream billing timeout', $errRow['error_message']);
        $this->assertNotNull($errRow['failed_at']);
    }

    public function test_falls_back_to_cache_lock_store_when_table_does_not_exist(): void
    {
        Schema::dropIfExists('webhook_deliveries');

        $store = new IdempotencyStore(
            db: $this->app->make(DatabaseManager::class),
            cache: $this->app->make(CacheFactory::class),
            config: ['driver' => 'auto', 'fallback_to_cache' => true],
        );

        $first = $store->claim('revenuecat', 'rc_cache_1', 'RENEWAL');
        $second = $store->claim('revenuecat', 'rc_cache_1', 'RENEWAL');

        $this->assertTrue($first->acquired);
        $this->assertSame('cache', $first->driver);
        $this->assertFalse($second->acquired);
        $this->assertSame('cache', $second->driver);

        $store->markProcessed('revenuecat', 'rc_cache_1');
        $record = $store->find('revenuecat', 'rc_cache_1');
        $this->assertNotNull($record);
        $this->assertSame('processed', $record['status']);
    }

    public function test_prune_older_than_supports_dry_run_and_live_deletion(): void
    {
        $store = $this->app->make(IdempotencyStore::class);

        $store->claim('stripe', 'evt_old_1', 'invoice.paid');
        $store->claim('github', 'evt_old_2', 'push');
        $store->claim('revenuecat', 'evt_recent_1', 'RENEWAL');

        $expiredAt = CarbonImmutable::now()->subDays(45)->toDateTimeString();
        $recentAt = CarbonImmutable::now()->subDays(5)->toDateTimeString();

        DB::table('webhook_deliveries')
            ->whereIn('event_id', ['evt_old_1', 'evt_old_2'])
            ->update(['created_at' => $expiredAt, 'updated_at' => $expiredAt]);

        DB::table('webhook_deliveries')
            ->where('event_id', 'evt_recent_1')
            ->update(['created_at' => $recentAt, 'updated_at' => $recentAt]);

        $dryRunCount = $store->pruneOlderThan(30, dryRun: true);
        $this->assertSame(2, $dryRunCount);
        $this->assertSame(3, DB::table('webhook_deliveries')->count());

        $prunedCount = $store->pruneOlderThan(30, dryRun: false);
        $this->assertSame(2, $prunedCount);
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
        $this->assertNotNull($store->find('revenuecat', 'evt_recent_1'));
    }
}
