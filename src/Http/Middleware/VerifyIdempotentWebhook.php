<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Http\Middleware;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookSignatureVerifier;
use AdamBlansett\IdempotentWebhooks\Events\WebhookReplayDetected;
use AdamBlansett\IdempotentWebhooks\Events\WebhookSignatureFailed;
use AdamBlansett\IdempotentWebhooks\Exceptions\InvalidWebhookSignatureException;
use AdamBlansett\IdempotentWebhooks\Jobs\ProcessVerifiedWebhookJob;
use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

final class VerifyIdempotentWebhook
{
    public function __construct(
        private readonly Container $container,
        private readonly ConfigRepository $config,
        private readonly IdempotencyStore $store,
    ) {
    }

    public function handle(Request $request, Closure $next, string $provider = 'default'): Response
    {
        $events = $this->container->make(Dispatcher::class);

        /** @var array<string, mixed>|null $providerConfig */
        $providerConfig = $this->config->get("idempotent-webhooks.providers.{$provider}");
        if (! is_array($providerConfig)) {
            $events->dispatch(new WebhookSignatureFailed(
                provider: $provider,
                reason: 'unknown_provider',
                message: "Webhook provider [{$provider}] is not configured.",
                headers: $request->headers->all(),
                ipAddress: $request->ip(),
            ));

            return new JsonResponse([
                'status' => 'rejected',
                'error' => 'unknown_provider',
                'message' => "Webhook provider [{$provider}] is not configured.",
            ], Response::HTTP_BAD_REQUEST);
        }

        $providerConfig['provider'] = $provider;

        try {
            $verifier = $this->resolveVerifier($providerConfig);
            $verifier->verify($request, $providerConfig);
        } catch (InvalidWebhookSignatureException $e) {
            $events->dispatch(new WebhookSignatureFailed(
                provider: $provider,
                reason: $e->reason,
                message: $e->getMessage(),
                headers: $request->headers->all(),
                ipAddress: $request->ip(),
            ));

            return new JsonResponse([
                'status' => 'rejected',
                'error' => $e->reason,
                'message' => $e->getMessage(),
            ], $e->statusCode);
        }

        $rawBody = $request->getContent();
        $decoded = $this->decodePayload($rawBody);
        if ($decoded === null) {
            return new JsonResponse([
                'status' => 'rejected',
                'error' => 'invalid_json',
                'message' => 'Webhook payload must be valid JSON.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $eventId = $this->extractEventId($request, $decoded, $providerConfig);
        if ($eventId === null) {
            return new JsonResponse([
                'status' => 'rejected',
                'error' => 'missing_event_id',
                'message' => 'Unable to determine webhook event ID for idempotency tracking.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $eventType = $this->extractEventType($request, $decoded, $providerConfig);
        $payloadHash = hash('sha256', $rawBody);
        $headers = $request->headers->all();

        $claim = $this->store->claim(
            provider: $provider,
            eventId: $eventId,
            eventType: $eventType,
            payload: $decoded,
            payloadHash: $payloadHash,
            headers: $headers,
        );

        if (! $claim->acquired) {
            $events->dispatch(new WebhookReplayDetected(
                provider: $provider,
                eventId: $eventId,
                eventType: $eventType,
                existingStatus: $claim->status,
                deliveryId: $claim->deliveryId,
            ));

            return new JsonResponse([
                'status' => 'duplicate',
                'provider' => $provider,
                'event_id' => $eventId,
            ], Response::HTTP_OK);
        }

        $handlerClass = is_string($providerConfig['handler'] ?? null) && $providerConfig['handler'] !== ''
            ? $providerConfig['handler']
            : (is_string($this->config->get('idempotent-webhooks.default_handler'))
                ? $this->config->get('idempotent-webhooks.default_handler')
                : null);

        $job = new ProcessVerifiedWebhookJob(
            provider: $provider,
            eventId: $eventId,
            eventType: $eventType,
            payload: $decoded,
            headers: $headers,
            handlerClass: $handlerClass !== '' ? $handlerClass : null,
        );

        $queueEnabled = (bool) ($providerConfig['queue_enabled'] ?? $this->config->get('idempotent-webhooks.queue.enabled', true));

        if ($queueEnabled) {
            $queueConnection = $providerConfig['queue_connection'] ?? $this->config->get('idempotent-webhooks.queue.connection');
            $queueName = $providerConfig['queue_name'] ?? $this->config->get('idempotent-webhooks.queue.name', 'webhooks');

            $connectionName = is_string($queueConnection) && $queueConnection !== '' ? $queueConnection : null;
            $targetQueue = is_string($queueName) && $queueName !== '' ? $queueName : null;

            if ($connectionName !== null) {
                $job->onConnection($connectionName);
            }
            if ($targetQueue !== null) {
                $job->onQueue($targetQueue);
            }

            /** @var QueueFactory $queues */
            $queues = $this->container->make(QueueFactory::class);
            $queue = $queues->connection($connectionName);

            if ($targetQueue !== null) {
                $queue->pushOn($targetQueue, $job);
            } else {
                $queue->push($job);
            }
        } else {
            $job->handle($this->container, $events, $this->store);
        }

        return $next($request);
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveVerifier(array $providerConfig): WebhookSignatureVerifier
    {
        $verifierClass = $providerConfig['verifier'] ?? null;
        if (! is_string($verifierClass) || $verifierClass === '') {
            throw new InvalidWebhookSignatureException(
                message: 'No signature verifier configured for provider.',
                reason: 'missing_verifier',
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        $verifier = $this->container->make($verifierClass);
        if (! $verifier instanceof WebhookSignatureVerifier) {
            throw new InvalidWebhookSignatureException(
                message: "Configured verifier [{$verifierClass}] must implement WebhookSignatureVerifier.",
                reason: 'invalid_verifier',
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        return $verifier;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(string $rawBody): ?array
    {
        if (trim($rawBody) === '') {
            return [];
        }

        $decoded = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $providerConfig
     */
    private function extractEventId(Request $request, array $payload, array $providerConfig): ?string
    {
        $headerName = $providerConfig['event_id_header'] ?? null;
        if (is_string($headerName) && $headerName !== '') {
            $headerVal = $request->header($headerName);
            if (is_string($headerVal) && trim($headerVal) !== '') {
                return trim($headerVal);
            }
        }

        $configuredPath = $providerConfig['event_id_path'] ?? null;
        $paths = is_array($configuredPath)
            ? array_values(array_filter($configuredPath, 'is_string'))
            : (is_string($configuredPath) && $configuredPath !== ''
                ? array_values(array_unique([$configuredPath, 'id', 'event.id', 'event_id']))
                : ['id', 'event.id', 'event_id']);

        foreach ($paths as $path) {
            $value = Arr::get($payload, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $providerConfig
     */
    private function extractEventType(Request $request, array $payload, array $providerConfig): ?string
    {
        $headerName = $providerConfig['event_type_header'] ?? null;
        if (is_string($headerName) && $headerName !== '') {
            $headerVal = $request->header($headerName);
            if (is_string($headerVal) && trim($headerVal) !== '') {
                return trim($headerVal);
            }
        }

        $configuredPath = $providerConfig['event_type_path'] ?? null;
        $paths = is_array($configuredPath)
            ? array_values(array_filter($configuredPath, 'is_string'))
            : (is_string($configuredPath) && $configuredPath !== ''
                ? array_values(array_unique([$configuredPath, 'type', 'event.type', 'event_type']))
                : ['type', 'event.type', 'event_type']);

        foreach ($paths as $path) {
            $value = Arr::get($payload, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
