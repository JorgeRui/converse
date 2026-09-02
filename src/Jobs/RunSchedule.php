<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Scheduling\ScheduleRegistrar;

class RunSchedule implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout;

    public string $token;

    public function __construct(public string $bot, public string $schedule)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = (int) config('converse.processing.timeout');
        $this->token = (string) Str::uuid();
    }

    public function handle(ScheduleRegistrar $schedules): void
    {
        $schedule = $schedules->find($this->bot, $this->schedule)
            ?? throw new InvalidBotException("Bot [{$this->bot}] has no schedule named [{$this->schedule}].");

        $schedule->run($this->token);
    }

    public function displayName(): string
    {
        return "converse:{$this->bot}:{$this->schedule}";
    }
}
