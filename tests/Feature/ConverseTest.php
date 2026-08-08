<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Drivers\Discord\DiscordDriver;
use Laravel\Converse\Drivers\Driver as BaseDriver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

it('merges the default driver, cache, queue, streaming, and concurrency config', function () {
    expect(config('converse.connections.slack.driver'))->toBe('slack')
        ->and(config('converse.connections.telegram.driver'))->toBe('telegram')
        ->and(config('converse.connections.telegram'))->toHaveKey('username', null)
        ->and(config('converse.connections.discord.driver'))->toBe('discord')
        ->and(config('converse.cache.store'))->toBeNull()
        ->and(config('converse.queue.connection'))->toBeNull()
        ->and(config('converse.streaming.interval'))->toBe(1000)
        ->and(config('converse.processing.concurrency.strategy'))->toBe('queue')
        ->and(config('converse.processing.concurrency.debounce'))->toBe(1500)
        ->and(config('converse.processing.concurrency.lock_seconds'))->toBe(90)
        ->and(config('converse.processing.concurrency.wait_seconds'))->toBe(60)
        ->and(config('converse.processing.approval_ttl'))->toBe(3600);
});

it('registers the webhook route', function () {
    $route = Route::getRoutes()->getByName('converse.webhook');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('converse/{bot}/{connection?}')
        ->and($route->methods())->toContain('POST');
});

it('registers the publishable config and routes stub', function () {
    expect(ServiceProvider::$publishGroups)->toHaveKeys(['converse-config', 'converse-bots']);
});

it('resolves each built-in connection from the manager by name', function () {
    expect(Converse::connection('slack'))->toBeInstanceOf(SlackDriver::class)
        ->and(Converse::connection('telegram'))->toBeInstanceOf(TelegramDriver::class)
        ->and(Converse::connection('discord'))->toBeInstanceOf(DiscordDriver::class)
        ->and(Converse::connection('slack')->connection())->toBe('slack');
});

it('supports multiple connections for the same driver', function () {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);

    $connection = Converse::connection('slack-hr');

    expect($connection)->toBeInstanceOf(SlackDriver::class)
        ->and($connection->connection())->toBe('slack-hr');
});

it('throws for undefined connections', function () {
    Converse::connection('nope');
})->throws(InvalidArgumentException::class, 'not defined');

it('supports Socialite-style custom drivers', function () {
    config()->set('converse.connections.whatsapp', ['driver' => 'whatsapp']);

    Converse::extend('whatsapp', fn ($app, array $config) => new FakeWhatsAppDriver($config));

    expect(Converse::connection('whatsapp'))->toBeInstanceOf(FakeWhatsAppDriver::class);
});

it('resolves users through the identify resolver', function () {
    Converse::identifyUsing(function (Author $author, string $driver) {
        expect($driver)->toBe('telegram');

        return $author->username === 'janedoe' ? new User : null;
    });

    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1', username: 'janedoe'),
    );

    expect($message->user())->toBeInstanceOf(User::class);
});

it('returns null from user() when no identify resolver is registered', function () {
    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1'),
    );

    expect($message->user())->toBeNull();
});

it('requires bots to declare a connection', function () {
    Converse::bot('lost')->connectionNames();
})->throws(RuntimeException::class, 'has no connection');

it('binds bots to connections given as a string or an array', function () {
    expect(Converse::bot('by-string')->connection('slack')->connectionNames())->toBe(['slack'])
        ->and(Converse::bot('by-array')->connection(['slack', 'telegram'])->connectionNames())->toBe(['slack', 'telegram']);
});

it('configures bot concurrency with a strategy string or options', function () {
    $queued = Converse::bot('queued')->concurrency('queue');
    $bursted = Converse::bot('bursted')->concurrency([
        'strategy' => 'burst',
        'debounce' => 750,
    ]);

    expect($queued->concurrencyOptions())->toBe([
        'strategy' => 'queue',
        'debounce' => 1500,
        'lock_seconds' => 90,
        'wait_seconds' => 60,
    ])->and($bursted->concurrencyOptions())->toBe([
        'strategy' => 'burst',
        'debounce' => 750,
        'lock_seconds' => 90,
        'wait_seconds' => 60,
    ]);
});

it('normalizes the configured concurrency debounce', function () {
    config()->set('converse.processing.concurrency.debounce', '750');

    expect(Converse::bot('configured')->concurrencyOptions()['debounce'])->toBe(750);
});

it('rejects unsupported concurrency strategies', function () {
    Converse::bot('invalid')->concurrency('concurrent');
})->throws(InvalidArgumentException::class, 'Unsupported concurrency strategy [concurrent]');

it('requires a non-negative burst debounce', function () {
    Converse::bot('invalid')->concurrency([
        'strategy' => 'burst',
        'debounce' => -1,
    ]);
})->throws(InvalidArgumentException::class, 'Concurrency debounce must be a non-negative integer');

it('binds bots to multiple connections, ignoring repeats', function () {
    $bot = Converse::bot('everywhere')->connection(['slack', 'telegram', 'discord'])->connection('slack');

    expect($bot->connectionNames())->toBe(['slack', 'telegram', 'discord'])
        ->and(Converse::connectionFor('everywhere', 'telegram'))->toBeInstanceOf(TelegramDriver::class);
});

it('reports the platform behind each connection', function () {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);
    config()->set('converse.connections.whatsapp', ['driver' => 'whatsapp']);

    Converse::extend('whatsapp', fn ($app, array $config) => new FakeWhatsAppDriver($config));

    expect(Converse::connection('slack')->platform())->toBe('slack')
        ->and(Converse::connection('slack-hr')->platform())->toBe('slack')
        ->and(Converse::connection('whatsapp')->platform())->toBe('whatsapp');
});

it('requires multi-connection bots to name the connection they are resolving', function () {
    Converse::bot('everywhere')->connection(['slack', 'telegram']);

    Converse::connectionFor('everywhere');
})->throws(RuntimeException::class, 'bound to multiple connections');

it('rejects connections the bot is not bound to', function () {
    Converse::bot('slack-only')->connection('slack');

    Converse::connectionFor('slack-only', 'telegram');
})->throws(RuntimeException::class, 'not bound to the [telegram] connection');

it('loads bot definitions from routes/bots.php broadcasting-style', function () {
    $provider = new ConverseServiceProvider(app());

    file_put_contents(base_path('routes/bots.php'), <<<'PHP'
    <?php

    Laravel\Converse\Facades\Converse::bot('from-routes-file')->connection('telegram');
    PHP);

    try {
        $provider->boot();

        expect(Converse::has('from-routes-file'))->toBeTrue();
    } finally {
        unlink(base_path('routes/bots.php'));
    }
});

class FakeWhatsAppDriver extends BaseDriver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|string $content): SentMessage
    {
        return new SentMessage($threadId, '1');
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        return $message;
    }
}
