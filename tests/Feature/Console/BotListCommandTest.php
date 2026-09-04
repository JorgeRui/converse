<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;

class ListedBot implements HandlesMessages
{
    public function handleMessage(Message $message): void
    {
        //
    }
}

it('reports that no bots are registered', function (): void {
    $this->artisan('converse:list')
        ->expectsOutputToContain('No bots have been registered.')
        ->assertSuccessful();
});

it('lists every bot with its handlers, connections, and schedules', function (): void {
    Converse::bot('support', ListedBot::class)->connection('slack')->debounce(3);

    Converse::agent('concierge', ScheduleAgent::class)
        ->connection('telegram')
        ->schedule('Summarize yesterday.', 'digest')
        ->in('telegram', '123')
        ->daily();

    expect(Artisan::call('converse:list'))->toBe(0)
        ->and(Artisan::output())
        ->toContain('support', 'handler', ListedBot::class, 'slack, terminal', '3s')
        ->toContain('concierge', 'agent', ScheduleAgent::class, 'telegram, terminal', 'digest');
});

it('lists a bot that only answers from the terminal', function (): void {
    Converse::bot('local', ListedBot::class);

    expect(Artisan::call('converse:list'))->toBe(0)
        ->and(Artisan::output())->toContain('local', 'terminal', '-');
});

it('lists a bot defined with a closure', function (): void {
    Converse::agent('closure', fn (): ScheduleAgent => new ScheduleAgent)->connection('slack');

    expect(Artisan::call('converse:list'))->toBe(0)
        ->and(Artisan::output())->toContain('closure', 'Closure');
});
