<?php

declare(strict_types=1);

namespace AdamBlansett\IdempotentWebhooks\Jobs;

use AdamBlansett\IdempotentWebhooks\Contracts\WebhookHandler;
use AdamBlansett\IdempotentWebhooks\Data\VerifiedWebhook;
use AdamBlansett\IdempotentWebhooks\Events\WebhookReceived;
use AdamBlansett\IdempotentWebhooks\Services\IdempotencyStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use InvalidArgumentException;
use Throwable;

final class ProcessVerifiedWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string|null>|string> $headers
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly array $payload,
        public readonly array $headers = [],
        public readonly ?string $handlerClass = null,
    ) {
    }

    public function handle(Container $container, Dispatcher $events, IdempotencyStore $store): void
    {
        $webhook = new VerifiedWebhook(
            provider: $this->provider,
            eventId: $this->eventId,
            eventType: $this->eventType,
            payload: $this->payload,
            headers: $this->headers,
        );

        try {
            if ($this->handlerClass !== null && $this->handlerClass !== '') {
                $handler = $container->make($this->handlerClass);

                if ($handler instanceof WebhookHandler || method_exists($handler, 'handle')) {
                    $handler->handle($webhook);
                } elseif (is_callable($handler)) {
                    $handler($webhook);
                } else {
                    throw new InvalidArgumentException(
                        "Webhook handler [{$this->handlerClass}] must implement WebhookHandler, define handle(), or be invokable."
                    );
                }
            }

            $events->dispatch(new WebhookReceived(
                provider: $this->provider,
                eventId: $this->eventId,
                eventType: $this->eventType,
                payload: $this->payload,
                headers: $this->headers,
            ));

            $store->markProcessed($this->provider, $this->eventId);
        } catch (Throwable $e) {
            $store->markFailed($this->provider, $this->eventId, $e->getMessage());

            throw $e;
        }
    }
}
