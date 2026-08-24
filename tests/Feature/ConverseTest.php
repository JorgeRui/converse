<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Drivers\Driver as BaseDriver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

it('merges the default driver, cache, queue, streaming, and concurrency config', function (): void {
    expect(config('converse.connections.slack.driver'))->toBe('slack')
        ->and(config('converse.connections.telegram.driver'))->toBe('telegram')
        ->and(config('converse.connections.telegram'))->toHaveKey('bot_username', null)
        ->and(config('converse.connections.whatsapp.driver'))->toBe('whatsapp')
        ->and(config('converse.cache.store'))->toBeNull()
        ->and(config('converse.queue.connection'))->toBeNull()
        ->and(config('converse.streaming.interval'))->toBe(1000)
        ->and(config('converse.processing.debounce'))->toBe(0)
        ->and(config('converse.processing.timeout'))->toBe(60)
        ->and(config('converse.processing.lock_ttl'))->toBe(90)
        ->and(config('converse.processing.lock_wait'))->toBe(60)
        ->and(config('converse.processing.approval_ttl'))->toBe(3600)
        ->and(config('converse.agent.history_limit'))->toBe(100);
});

it('keeps package defaults for nested keys the published config omits', function (): void {
    config()->set('converse.processing', ['debounce' => 5]);

    $this->app->register(new ConverseServiceProvider($this->app), true);

    expect(config('converse.processing.debounce'))->toBe(5)
        ->and(config('converse.processing.timeout'))->toBe(60)
        ->and(config('converse.processing.lock_ttl'))->toBe(90)
        ->and(config('converse.processing.lock_wait'))->toBe(60)
        ->and(config('converse.processing.approval_ttl'))->toBe(3600);
});

it('registers the webhook route', function (): void {
    $route = Route::getRoutes()->getByName('converse.webhook');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('converse/{bot}/{connection}')
        ->and($route->methods())->toContain('POST');
});

it('registers the publishable config and routes stub', function (): void {
    expect(ServiceProvider::$publishGroups)->toHaveKeys(['converse-config', 'converse-bots']);
});

it('resolves each built-in connection from the manager by name', function (): void {
    expect(Converse::connection('slack'))->toBeInstanceOf(SlackDriver::class)
        ->and(Converse::connection('telegram'))->toBeInstanceOf(TelegramDriver::class)
        ->and(Converse::connection('whatsapp'))->toBeInstanceOf(WhatsAppDriver::class)
        ->and(Converse::connection('slack')->connection())->toBe('slack');
});

it('supports multiple connections for the same driver', function (): void {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);

    $connection = Converse::connection('slack-hr');

    expect($connection)->toBeInstanceOf(SlackDriver::class)
        ->and($connection->connection())->toBe('slack-hr');
});

it('throws for undefined connections', function (): void {
    Converse::connection('nope');
})->throws(InvalidArgumentException::class, 'not defined');

it('supports Socialite-style custom drivers', function (): void {
    config()->set('converse.connections.whatsapp', ['driver' => 'whatsapp']);

    Converse::extend('whatsapp', fn ($app, array $config): FakeWhatsAppDriver => new FakeWhatsAppDriver($config));

    expect(Converse::connection('whatsapp'))->toBeInstanceOf(FakeWhatsAppDriver::class);
});

it('resolves users through the registered user resolver', function (): void {
    Converse::resolveUsersUsing(function (Author $author, string $connection): ?User {
        expect($connection)->toBe('telegram');

        return $author->username === 'janedoe' ? new User : null;
    });

    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1', username: 'janedoe'),
    );

    expect($message->user())->toBeInstanceOf(User::class);
});

it('returns null from user() when no user resolver is registered', function (): void {
    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1'),
    );

    expect($message->user())->toBeNull();
});

it('requires bots to declare a connection', function (): void {
    Converse::bot('lost')->connectionNames();
})->throws(RuntimeException::class, 'has no connection');

it('strictly looks up registered bots without declaring missing bots', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => $registrar->registered('missing'))
        ->toThrow(RuntimeException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('binds bots to connections given as a string or an array', function (): void {
    expect(Converse::bot('by-string')->connection('slack')->connectionNames())->toBe(['slack'])
        ->and(Converse::bot('by-array')->connection(['slack', 'telegram'])->connectionNames())->toBe(['slack', 'telegram']);
});

it('overrides the configured debounce per bot', function (): void {
    expect(Converse::bot('default')->debounceSeconds())->toBe(0)
        ->and(Converse::bot('overridden')->debounce(2)->debounceSeconds())->toBe(2);
});

it('rejects a configured debounce that is not an integer', function (): void {
    config()->set('converse.processing.debounce', '2');

    Converse::bot('configured')->debounceSeconds();
})->throws(InvalidArgumentException::class);

it('requires a non-negative debounce', function (): void {
    Converse::bot('invalid')->debounce(-1);
})->throws(InvalidArgumentException::class, 'Debounce [-1] must be a non-negative integer');

it('binds bots to multiple connections, ignoring repeats', function (): void {
    $bot = Converse::bot('everywhere')->connection(['slack', 'telegram', 'whatsapp'])->connection('slack');

    expect($bot->connectionNames())->toBe(['slack', 'telegram', 'whatsapp'])
        ->and(Converse::connectionFor('everywhere', 'telegram'))->toBeInstanceOf(TelegramDriver::class);
});

it('reports the platform behind each connection', function (): void {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);
    config()->set('converse.connections.whatsapp', ['driver' => 'whatsapp']);

    Converse::extend('whatsapp', fn ($app, array $config): FakeWhatsAppDriver => new FakeWhatsAppDriver($config));

    expect(Converse::connection('slack')->platform())->toBe('slack')
        ->and(Converse::connection('slack-hr')->platform())->toBe('slack')
        ->and(Converse::connection('whatsapp')->platform())->toBe('whatsapp');
});

it('rejects connections the bot is not bound to', function (): void {
    Converse::bot('slack-only')->connection('slack');

    Converse::connectionFor('slack-only', 'telegram');
})->throws(RuntimeException::class, 'not bound to the [telegram] connection');

it('does not declare unknown bots while resolving their connections', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => $registrar->connectionFor('missing', 'telegram'))
        ->toThrow(RuntimeException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('requires incoming events to use a connection bound to a registered bot', function (): void {
    Converse::bot('slack-only')->connection('slack');

    Converse::incoming('slack-only', new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1'),
    ));
})->throws(RuntimeException::class, 'not bound to the [telegram] connection');

it('does not declare unknown bots receiving incoming events', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => Converse::incoming('missing', new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1'),
    )))->toThrow(RuntimeException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('opens channels and threads from a bot bound to the connection', function (): void {
    $bot = Converse::bot('support')->connection('slack');

    $channel = $bot->channel('slack', 'C123');
    $thread = $bot->thread('slack', 'C123', '1700000000.000100');

    expect($channel->channelId->channel)->toBe('C123')
        ->and($thread->threadId->thread)->toBe('1700000000.000100')
        ->and($thread->threadId->connection)->toBe('slack');
});

it('refuses to open a channel on a connection the bot is not bound to', function (): void {
    Converse::bot('slack-only')->connection('slack')->channel('telegram', 'C123');
})->throws(RuntimeException::class, 'not bound to the [telegram] connection');

it('validates bot bindings in registrar conversation factories', function (): void {
    Converse::bot('slack-only')->connection('slack');

    expect(fn () => Converse::threadFor(new ThreadId('telegram', 'C123'), bot: 'slack-only'))
        ->toThrow(RuntimeException::class, 'not bound to the [telegram] connection')
        ->and(fn () => Converse::channelFor(new ChannelId('telegram', 'C123'), bot: 'missing'))
        ->toThrow(RuntimeException::class, 'Bot [missing] is not registered');
});

it('loads bot definitions from routes/bot.php broadcasting-style', function (): void {
    $provider = new ConverseServiceProvider(app());

    file_put_contents(base_path('routes/bot.php'), <<<'PHP'
    <?php

    Laravel\Converse\Facades\Converse::bot('from-routes-file')->connection('telegram');
    PHP);

    try {
        $provider->boot();

        expect(Converse::has('from-routes-file'))->toBeTrue();
    } finally {
        unlink(base_path('routes/bot.php'));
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

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($threadId, '1');
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}
