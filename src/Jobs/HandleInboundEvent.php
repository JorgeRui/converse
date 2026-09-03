<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Actions\CreateInboundAttachmentsAction;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\Drivers\Driver;

class HandleInboundEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(protected string $bot, protected string $chatConnection, protected array $payload)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = (int) config('converse.processing.timeout');
    }

    public function bot(): string
    {
        return $this->bot;
    }

    public function chatConnection(): string
    {
        return $this->chatConnection;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function handle(BotRegistrar $registrar, ConcurrencyManager $concurrency, CreateInboundAttachmentsAction $action): void
    {
        $bot = $registrar->registered($this->bot);

        $driver = $registrar->connectionFor($this->bot, $this->chatConnection);

        $deadline = microtime(true) + max(1.0, $this->timeout / 2);

        foreach ($driver->events($this->payload) as $event) {
            if (! $concurrency->handles($bot, $event)) {
                continue;
            }

            $this->stage($action, $driver, $event, $deadline);

            $concurrency->dispatch($bot, $event);
        }
    }

    protected function stage(CreateInboundAttachmentsAction $action, Driver $driver, object $event, float $deadline): void
    {
        match (true) {
            $event instanceof Message => $action->handle($driver, $event, $deadline),
            $event instanceof MessageUpdated => $action->handle($driver, $event->message(), $deadline),
            default => null,
        };
    }
}
