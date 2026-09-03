<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Thread;
use Throwable;

class ProcessPendingMessages implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout;

    public function __construct(protected string $bot, protected Thread $thread, protected int $settled = 0)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = (int) config('converse.processing.timeout');
    }

    public function bot(): string
    {
        return $this->bot;
    }

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function settled(): int
    {
        return $this->settled;
    }

    public function tries(): int
    {
        return max(1, (int) config('converse.processing.max_attempts'));
    }

    public function handle(ConcurrencyManager $concurrency): void
    {
        $concurrency->processPending($this->bot, $this->thread, $this->settled);
    }

    public function failed(?Throwable $exception): void
    {
        Container::getInstance()->make(ConcurrencyManager::class)->release($this->bot, $this->thread);
    }
}
