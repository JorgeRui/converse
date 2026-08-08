<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Message;

class HandleInboundEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public string $bot, public string $chatConnection, public array $payload)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.queue'));
    }

    public function handle(BotRegistrar $registrar, ConcurrencyManager $concurrency): void
    {
        $bot = $registrar->bot($this->bot);

        $driver = $registrar->connection($this->chatConnection);

        foreach ($driver->events($this->payload) as $event) {
            $event instanceof Message
                ? $concurrency->enqueue($bot, $driver, $event)
                : $concurrency->process($bot, $driver, $event);
        }
    }
}
