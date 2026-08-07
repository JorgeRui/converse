<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Conversation;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\State\ConversationStore;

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

    public function handle(BotRegistrar $registrar, ConversationStore $store, EventRouter $router): void
    {
        $bot = $registrar->bot($this->bot);

        $driver = $registrar->connection($this->chatConnection);

        foreach ($driver->events($this->payload) as $event) {
            $lock = $store->lock($event->key);

            $lock->block((int) config('converse.processing.wait_seconds'), function () use ($bot, $driver, $event, $router, $store): void {
                if ($event->id !== null && $store->wasProcessed($driver->connection(), $event->id)) {
                    return;
                }

                $router->route($bot, $event, new Conversation($event->key, $driver, $store, $event->author));

                if ($event->id !== null) {
                    $store->markProcessed($driver->connection(), $event->id);
                }
            });
        }
    }
}
