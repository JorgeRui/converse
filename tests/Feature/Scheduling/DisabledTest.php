<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Scheduling\ScheduleRegistrar;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;

it('attaches nothing to the Laravel scheduler when schedules are disabled', function (): void {
    config()->set('converse.schedules.enabled', false);

    Converse::agent('support', ScheduleAgent::class)
        ->connection('slack')
        ->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->daily();

    expect(app(LaravelSchedule::class)->events())->toBeEmpty();
});

it('validates nothing when schedules are disabled', function (): void {
    config()->set('converse.schedules.enabled', false);

    Converse::agent('support', ScheduleAgent::class)
        ->connection('slack')
        ->schedule('Summarize yesterday.', 'digest');

    app(ScheduleRegistrar::class)->validate();
})->throwsNoExceptions();
