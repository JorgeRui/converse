<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\ThreadId;
use Throwable;

class ProcessPendingMessages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public string $bot,
        public ThreadId $threadId,
        public int $notBefore = 0,
    ) {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.queue'));
    }

    public function handle(ConcurrencyManager $concurrency): void
    {
        $remaining = $this->notBefore - (int) floor(microtime(true) * 1000);

        if ($remaining > 0) {
            usleep($remaining * 1000);
        }

        $concurrency->processPending($this->bot, $this->threadId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ConcurrencyManager::class)->release($this->bot, $this->threadId);
    }
}
