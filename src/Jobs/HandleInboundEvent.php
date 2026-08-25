<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ConcurrencyManager;

class HandleInboundEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public ?int $timeout = null;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public string $bot, public string $chatConnection, public array $payload)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = config()->integer('converse.processing.timeout');
    }

    public function handle(BotRegistrar $registrar, ConcurrencyManager $concurrency): void
    {
        $bot = $registrar->registered($this->bot);

        $driver = $registrar->connectionFor($this->bot, $this->chatConnection);

        foreach ($driver->events($this->payload) as $event) {
            $concurrency->dispatch($bot, $event);
        }
    }
}
