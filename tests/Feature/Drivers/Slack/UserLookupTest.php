<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('fetches a user profile and caches it', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'user' => [
        'id' => 'U123',
        'name' => 'janedoe',
        'real_name' => 'Jane Doe',
        'is_bot' => false,
        'profile' => ['display_name' => 'Jane', 'email' => 'jane@example.com'],
    ]])]);

    $user = $this->driver->userInfo('U123');
    $coordinator = app(ThreadCoordinator::class);

    expect($user->id())->toBe('U123')
        ->and($user->name())->toBe('Jane')
        ->and($user->username())->toBe('janedoe')
        ->and($user->isBot())->toBeFalse()
        ->and($coordinator->store()->get($coordinator->cacheKey('user-info', 'slack', 'U123')))->not->toContain('jane@example.com')
        ->and($this->driver->userInfo('U123')->name())->toBe('Jane');

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'users.info')
        && $request['user'] === 'U123');
});

it('falls back to the real name and returns null for unknown users', function (): void {
    Http::fake([
        'slack.com/*' => Http::sequence()
            ->push(['ok' => true, 'user' => ['id' => 'U124', 'name' => 'sam', 'real_name' => 'Sam Smith', 'profile' => ['display_name' => '']]])
            ->push(['ok' => false, 'error' => 'user_not_found']),
    ]);

    expect($this->driver->userInfo('U124')->name())->toBe('Sam Smith')
        ->and($this->driver->userInfo('U999'))->toBeNull();
});
