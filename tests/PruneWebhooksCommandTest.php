<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Tests;

use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class PruneWebhooksCommandTest extends TestCase
{
    public function test_webhooks_prune_dry_run_counts_without_deleting_and_supports_json(): void
    {
        $store = $this->app->make(IdempotencyStore::class);
        $store->claim('stripe', 'evt_prune_dry_1', 'invoice.paid');
        $store->claim('github', 'evt_prune_dry_2', 'push');
        $store->claim('revenuecat', 'evt_prune_keep_1', 'RENEWAL');

        $oldTimestamp = CarbonImmutable::now()->subDays(40)->toDateTimeString();
        $recentTimestamp = CarbonImmutable::now()->subDays(10)->toDateTimeString();

        DB::table('webhook_deliveries')
            ->whereIn('event_id', ['evt_prune_dry_1', 'evt_prune_dry_2'])
            ->update(['created_at' => $oldTimestamp, 'updated_at' => $oldTimestamp]);

        DB::table('webhook_deliveries')
            ->where('event_id', 'evt_prune_keep_1')
            ->update(['created_at' => $recentTimestamp, 'updated_at' => $recentTimestamp]);

        $exitCode = Artisan::call('webhooks:prune', [
            '--days' => '30',
            '--dry-run' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('ok', $decoded['status']);
        $this->assertTrue($decoded['dry_run']);
        $this->assertSame(30, $decoded['days']);
        $this->assertSame(2, $decoded['pruned']);
        $this->assertSame(3, DB::table('webhook_deliveries')->count());
    }

    public function test_webhooks_prune_deletes_expired_records_and_preserves_recent_records(): void
    {
        $store = $this->app->make(IdempotencyStore::class);
        $store->claim('stripe', 'evt_prune_live_1', 'invoice.paid');
        $store->claim('github', 'evt_prune_live_2', 'issues');
        $store->claim('revenuecat', 'evt_prune_live_recent', 'INITIAL_PURCHASE');

        $oldTimestamp = CarbonImmutable::now()->subDays(31)->toDateTimeString();
        $recentTimestamp = CarbonImmutable::now()->subDays(29)->toDateTimeString();

        DB::table('webhook_deliveries')
            ->whereIn('event_id', ['evt_prune_live_1', 'evt_prune_live_2'])
            ->update(['created_at' => $oldTimestamp, 'updated_at' => $oldTimestamp]);

        DB::table('webhook_deliveries')
            ->where('event_id', 'evt_prune_live_recent')
            ->update(['created_at' => $recentTimestamp, 'updated_at' => $recentTimestamp]);

        $this->artisan('webhooks:prune', ['--days' => '30'])
            ->expectsOutputToContain('Pruned 2 webhook delivery record(s) older than 30 day(s).')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('webhook_deliveries')->count());
        $this->assertSame(1, DB::table('webhook_deliveries')->where('event_id', 'evt_prune_live_recent')->count());
    }

    public function test_webhooks_prune_rejects_invalid_days_option(): void
    {
        $exitCode = Artisan::call('webhooks:prune', [
            '--days' => '-5',
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('error', $decoded['status']);
    }
}
