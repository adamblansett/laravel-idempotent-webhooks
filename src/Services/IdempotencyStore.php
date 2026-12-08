<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Services;

use AdamBlansett\IdempotentWebhooks\Data\IdempotencyClaimResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

final class IdempotencyStore
{
    private const SENSITIVE_HEADERS = [
        'authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
    ];

    private readonly string $driver;
    private readonly ?string $connection;
    private readonly string $table;
    private readonly ?string $cacheStore;
    private readonly string $cachePrefix;
    private readonly int $cacheTtlSeconds;
    private readonly bool $fallbackToCache;
    private readonly bool $storePayload;
    private readonly bool $storeHeaders;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ?CacheFactory $cache = null,
        array $config = [],
    ) {
        $this->driver = is_string($config['driver'] ?? null) ? $config['driver'] : 'auto';
        $this->connection = is_string($config['connection'] ?? null) && $config['connection'] !== ''
            ? $config['connection']
            : null;
        $this->table = is_string($config['table'] ?? null) && $config['table'] !== ''
            ? $config['table']
            : 'webhook_deliveries';
        $this->cacheStore = is_string($config['cache_store'] ?? null) && $config['cache_store'] !== ''
            ? $config['cache_store']
            : null;
        $this->cachePrefix = is_string($config['cache_prefix'] ?? null) && $config['cache_prefix'] !== ''
            ? $config['cache_prefix']
            : 'idempotent_webhook:';
        $this->cacheTtlSeconds = max(60, (int) ($config['cache_ttl_seconds'] ?? 86400));
        $this->fallbackToCache = (bool) ($config['fallback_to_cache'] ?? true);
        $this->storePayload = (bool) ($config['store_payload'] ?? true);
        $this->storeHeaders = (bool) ($config['store_headers'] ?? true);
    }

    /**
     * Atomically claim an event delivery for processing.
     *
     * @param array<string, mixed> $payload
     * @param array<string, list<string|null>|string> $headers
     */
    public function claim(
        string $provider,
        string $eventId,
        ?string $eventType = null,
        array $payload = [],
        ?string $payloadHash = null,
        array $headers = [],
    ): IdempotencyClaimResult {
        if ($this->driver === 'cache') {
            return $this->claimViaCache($provider, $eventId, $eventType);
        }

        if ($this->driver === 'auto' && ! $this->databaseTableExists()) {
            if ($this->fallbackToCache && $this->cache !== null) {
                return $this->claimViaCache($provider, $eventId, $eventType);
            }
        }

        try {
            $now = CarbonImmutable::now()->toDateTimeString();
            $id = (int) $this->dbConnection()->table($this->table)->insertGetId([
                'provider' => $provider,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'status' => 'received',
                'payload_hash' => $payloadHash,
                'headers' => $this->storeHeaders
                    ? json_encode($this->sanitizeHeaders($headers), JSON_THROW_ON_ERROR)
                    : null,
                'payload' => $this->storePayload
                    ? json_encode($payload, JSON_THROW_ON_ERROR)
                    : null,
                'attempts' => 1,
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return new IdempotencyClaimResult(
                acquired: true,
                provider: $provider,
                eventId: $eventId,
                status: 'received',
                deliveryId: $id,
                driver: 'database',
            );
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->dbConnection()
                    ->table($this->table)
                    ->select(['id', 'status'])
                    ->where('provider', $provider)
                    ->where('event_id', $eventId)
                    ->first();

                return new IdempotencyClaimResult(
                    acquired: false,
                    provider: $provider,
                    eventId: $eventId,
                    status: is_object($existing) && isset($existing->status) ? (string) $existing->status : 'received',
                    deliveryId: is_object($existing) && isset($existing->id) ? (int) $existing->id : null,
                    driver: 'database',
                );
            }

            if (($this->driver === 'auto' || $this->fallbackToCache) && $this->cache !== null && $this->isMissingTableException($e)) {
                return $this->claimViaCache($provider, $eventId, $eventType);
            }

            throw $e;
        }
    }

    public function markProcessed(string $provider, string $eventId): void
    {
        $now = CarbonImmutable::now();

        if ($this->shouldUseDatabase()) {
            $this->dbConnection()
                ->table($this->table)
                ->where('provider', $provider)
                ->where('event_id', $eventId)
                ->update([
                    'status' => 'processed',
                    'error_message' => null,
                    'processed_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
        }

        $this->updateCacheStatus($provider, $eventId, [
            'status' => 'processed',
            'processed_at' => $now->toIso8601String(),
            'error_message' => null,
        ]);
    }

    public function markFailed(string $provider, string $eventId, ?string $errorMessage = null): void
    {
        $now = CarbonImmutable::now();
        $truncatedError = $errorMessage !== null ? mb_substr($errorMessage, 0, 2000) : null;

        if ($this->shouldUseDatabase()) {
            $this->dbConnection()
                ->table($this->table)
                ->where('provider', $provider)
                ->where('event_id', $eventId)
                ->update([
                    'status' => 'failed',
                    'error_message' => $truncatedError,
                    'failed_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);
        }

        $this->updateCacheStatus($provider, $eventId, [
            'status' => 'failed',
            'failed_at' => $now->toIso8601String(),
            'error_message' => $truncatedError,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $provider, string $eventId): ?array
    {
        if ($this->shouldUseDatabase()) {
            $row = $this->dbConnection()
                ->table($this->table)
                ->where('provider', $provider)
                ->where('event_id', $eventId)
                ->first();

            if (is_object($row)) {
                return (array) $row;
            }
        }

        if ($this->cache !== null) {
            $cached = $this->cacheRepository()->get($this->cacheKey($provider, $eventId));
            if (is_array($cached)) {
                return $cached;
            }
        }

        return null;
    }

    /**
     * Prune database delivery records older than the given number of days.
     */
    public function pruneOlderThan(int $days, bool $dryRun = false): int
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Retention days must be zero or greater.');
        }

        if (! $this->shouldUseDatabase()) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->subDays($days)->toDateTimeString();

        $query = $this->dbConnection()
            ->table($this->table)
            ->where('created_at', '<', $cutoff);

        if ($dryRun) {
            return (int) $query->count();
        }

        return (int) $query->delete();
    }

    private function claimViaCache(string $provider, string $eventId, ?string $eventType): IdempotencyClaimResult
    {
        $repo = $this->cacheRepository();
        $key = $this->cacheKey($provider, $eventId);
        $entry = [
            'provider' => $provider,
            'event_id' => $eventId,
            'event_type' => $eventType,
            'status' => 'received',
            'received_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $store = $repo->getStore();
        if ($store instanceof LockProvider) {
            $lock = $store->lock($key . ':lock', 10);
            $acquired = $lock->block(3, function () use ($repo, $key, $entry, $provider, $eventId): IdempotencyClaimResult {
                $existing = $repo->get($key);
                if (is_array($existing)) {
                    return new IdempotencyClaimResult(
                        acquired: false,
                        provider: $provider,
                        eventId: $eventId,
                        status: (string) ($existing['status'] ?? 'received'),
                        deliveryId: null,
                        driver: 'cache',
                    );
                }

                $repo->put($key, $entry, $this->cacheTtlSeconds);

                return new IdempotencyClaimResult(
                    acquired: true,
                    provider: $provider,
                    eventId: $eventId,
                    status: 'received',
                    deliveryId: null,
                    driver: 'cache',
                );
            });

            return $acquired;
        }

        if ($repo->add($key, $entry, $this->cacheTtlSeconds)) {
            return new IdempotencyClaimResult(
                acquired: true,
                provider: $provider,
                eventId: $eventId,
                status: 'received',
                deliveryId: null,
                driver: 'cache',
            );
        }

        $existing = $repo->get($key);

        return new IdempotencyClaimResult(
            acquired: false,
            provider: $provider,
            eventId: $eventId,
            status: is_array($existing) ? (string) ($existing['status'] ?? 'received') : 'received',
            deliveryId: null,
            driver: 'cache',
        );
    }

    /**
     * @param array<string, mixed> $updates
     */
    private function updateCacheStatus(string $provider, string $eventId, array $updates): void
    {
        if ($this->cache === null) {
            return;
        }

        $repo = $this->cacheRepository();
        $key = $this->cacheKey($provider, $eventId);
        $existing = $repo->get($key);

        if (is_array($existing)) {
            $repo->put($key, array_merge($existing, $updates), $this->cacheTtlSeconds);
        }
    }

    private function shouldUseDatabase(): bool
    {
        if ($this->driver === 'cache') {
            return false;
        }

        if ($this->driver === 'database') {
            return true;
        }

        return $this->databaseTableExists();
    }

    private function databaseTableExists(): bool
    {
        try {
            return $this->db->connection($this->connection)->getSchemaBuilder()->hasTable($this->table);
        } catch (Throwable) {
            return false;
        }
    }

    private function dbConnection(): ConnectionInterface
    {
        return $this->db->connection($this->connection);
    }

    private function cacheRepository(): CacheRepository
    {
        return $this->cache->store($this->cacheStore);
    }

    private function cacheKey(string $provider, string $eventId): string
    {
        return $this->cachePrefix . sha1($provider . '|' . $eventId);
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (in_array($sqlState, ['23000', '23505'], true)) {
            $message = strtolower($e->getMessage());

            return str_contains($message, 'unique')
                || str_contains($message, 'duplicate')
                || str_contains($message, 'integrity constraint');
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'unique constraint failed')
            || str_contains($message, 'duplicate entry');
    }

    private function isMissingTableException(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (in_array($sqlState, ['42S02', '42P01'], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'undefined table');
    }

    /**
     * @param array<string, list<string|null>|string> $headers
     * @return array<string, list<string|null>|string>
     */
    private function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), self::SENSITIVE_HEADERS, true)) {
                continue;
            }
            $sanitized[$name] = $value;
        }

        return $sanitized;
    }
}
