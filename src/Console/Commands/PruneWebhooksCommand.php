<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Console\Commands;

use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class PruneWebhooksCommand extends Command
{
    /** @var string */
    protected $signature = 'webhooks:prune
        {--days=30 : Delete webhook deliveries older than this many days}
        {--dry-run : Report how many deliveries would be pruned without deleting them}
        {--json : Output the prune summary as JSON}';

    /** @var string */
    protected $description = 'Prune old webhook delivery records from the idempotency store';

    public function handle(IdempotencyStore $store): int
    {
        $rawDays = $this->option('days');
        $asJson = (bool) $this->option('json');
        $dryRun = (bool) $this->option('dry-run');

        if (! is_scalar($rawDays) || ! ctype_digit(trim((string) $rawDays))) {
            if ($asJson) {
                $this->line((string) json_encode([
                    'status' => 'error',
                    'message' => 'The --days option must be a non-negative integer.',
                ], JSON_THROW_ON_ERROR));
            } else {
                $this->error('The --days option must be a non-negative integer.');
            }

            return self::FAILURE;
        }

        $days = (int) trim((string) $rawDays);
        $count = $store->pruneOlderThan($days, $dryRun);
        $cutoff = CarbonImmutable::now()->subDays($days)->toIso8601String();

        if ($asJson) {
            $this->line((string) json_encode([
                'status' => 'ok',
                'dry_run' => $dryRun,
                'days' => $days,
                'cutoff' => $cutoff,
                'pruned' => $count,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("Dry run: {$count} webhook delivery record(s) older than {$days} day(s) would be pruned.");
        } else {
            $this->info("Pruned {$count} webhook delivery record(s) older than {$days} day(s).");
        }

        return self::SUCCESS;
    }
}
