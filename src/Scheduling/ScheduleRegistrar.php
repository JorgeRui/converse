<?php

declare(strict_types=1);

namespace Laravel\Converse\Scheduling;

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;

class ScheduleRegistrar
{
    public function __construct(protected BotRegistrar $bots) {}

    /**
     * @return array<int, Schedule>
     */
    public function all(): array
    {
        return collect($this->bots->bots())
            ->flatMap(fn (Bot $bot): array => array_values($bot->schedules()))
            ->all();
    }

    public function find(string $bot, string $name): ?Schedule
    {
        return $this->bots->registered($bot)->schedules()[$name] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function names(string $bot): array
    {
        return array_keys($this->bots->registered($bot)->schedules());
    }

    public function enabled(): bool
    {
        return config()->boolean('converse.schedules.enabled', true);
    }

    public function register(LaravelSchedule $schedule): void
    {
        if (! $this->enabled()) {
            return;
        }

        foreach ($this->all() as $definition) {
            $definition->register($schedule);
        }
    }

    public function validate(): void
    {
        if (! $this->enabled()) {
            return;
        }

        foreach ($this->all() as $definition) {
            $definition->validate();
        }
    }
}
