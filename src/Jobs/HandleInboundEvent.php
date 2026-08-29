<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Attachments\AttachmentStager;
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
    public function __construct(public string $bot, public string $chatConnection, public array $payload)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = (int) config('converse.processing.timeout');
    }

    public function handle(BotRegistrar $registrar, ConcurrencyManager $concurrency, AttachmentStager $stager): void
    {
        $bot = $registrar->registered($this->bot);

        $driver = $registrar->connectionFor($this->bot, $this->chatConnection);

        $deadline = microtime(true) + max(1.0, $this->timeout / 2);

        foreach ($driver->events($this->payload) as $event) {
            $this->stage($stager, $driver, $event, $deadline);

            $concurrency->dispatch($bot, $event);
        }
    }

    protected function stage(AttachmentStager $stager, Driver $driver, object $event, float $deadline): void
    {
        match (true) {
            $event instanceof Message => $stager->stage($driver, $event, $deadline),
            $event instanceof MessageUpdated => $stager->stage($driver, $event->message, $deadline),
            default => null,
        };
    }
}
