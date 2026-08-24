<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\ValueObjects\ThreadId;
use Throwable;

class ProcessPendingMessages implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public ?int $timeout = null;

    public function __construct(
        public string $bot,
        public ThreadId $threadId,
        public ?string $owner = null,
    ) {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = config()->integer('converse.processing.timeout');
    }

    public function handle(ConcurrencyManager $concurrency): void
    {
        $concurrency->processPending($this->bot, $this->threadId, $this->owner);
    }

    public function failed(?Throwable $exception): void
    {
        app(ConcurrencyManager::class)->release($this->bot, $this->threadId, $this->owner);
    }
}
