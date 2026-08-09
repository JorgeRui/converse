<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Laravel\Converse\Action;
use Laravel\Converse\Author;
use Laravel\Converse\Bot;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\ThreadId;

class SupportBot implements HandlesActions, HandlesCommands, HandlesFallback, HandlesMentions, HandlesReactions
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleMention(Message $message): void
    {
        self::$handled[] = 'mention:'.$message->thread()->threadId->channel;
    }

    public function handleCommand(Command $command): void
    {
        self::$handled[] = 'command:'.$command->command;
    }

    public function handleAction(Action $action): void
    {
        self::$handled[] = 'action:'.$action->actionId;
    }

    public function handleReaction(Reaction $reaction): void
    {
        self::$handled[] = 'reaction:'.$reaction->emoji;
    }

    public function handleFallback(BotEvent $event): void
    {
        self::$handled[] = 'fallback:'.$event::class;
    }
}

class BotAwareHandler implements HandlesMentions
{
    public static ?string $seen = null;

    public static ?string $resolved = null;

    public function __construct(protected Bot $bot) {}

    public function handleMention(Message $message): void
    {
        self::$seen = $this->bot->name;
        self::$resolved = $this->bot->user()?->getAuthIdentifier();
    }
}

function botMessage(array $overrides = []): Message
{
    return new Message(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        author: new Author('U1'),
        isMention: $overrides['isMention'] ?? false,
    );
}

beforeEach(function () {
    Converse::fake();

    SupportBot::$handled = [];

    Converse::bot('support')->connection('telegram')->handledBy(SupportBot::class);
});

it('routes each event to the contract method the handler implements', function () {
    Converse::incoming('support', botMessage(['isMention' => true]));
    Converse::incoming('support', new Command(new ThreadId('telegram', 'C1', 'T1'), 'status', new Author('U1')));
    Converse::incoming('support', new Action(new ThreadId('telegram', 'C1', 'T1'), 'approve', new Author('U1')));
    Converse::incoming('support', new Reaction(new ThreadId('telegram', 'C1', 'T1'), '👍', new Author('U1')));

    expect(SupportBot::$handled)->toBe([
        'mention:C1',
        'command:status',
        'action:approve',
        'reaction:👍',
    ]);
});

it('routes any command to the catch-all rather than requiring registration by name', function () {
    Converse::incoming('support', new Command(new ThreadId('telegram', 'C1', 'T1'), 'anything', new Author('U1')));

    expect(SupportBot::$handled)->toBe(['command:anything']);
});

it('falls back for events the handler has no contract for', function () {
    Converse::incoming('support', botMessage());

    expect(SupportBot::$handled)->toBe(['fallback:'.Message::class]);
});

it('prefers a handler registered by name over the catch-all', function () {
    Converse::bot('scoped')
        ->connection('telegram')
        ->handledBy(SupportBot::class)
        ->onCommand('/status', function (Command $command): void {
            SupportBot::$handled[] = 'named';
        });

    Converse::incoming('scoped', new Command(new ThreadId('telegram', 'C1', 'T1'), 'status', new Author('U1')));
    Converse::incoming('scoped', new Command(new ThreadId('telegram', 'C1', 'T1'), 'other', new Author('U1')));

    expect(SupportBot::$handled)->toBe(['named', 'command:other']);
});

it('resolves the thread from an event that was never routed', function () {
    Converse::bot('lazy')->connection('telegram');

    $message = botMessage();

    expect($message->thread()->threadId->channel)->toBe('C1');
});

it('injects the bot into a handler class constructor', function () {
    BotAwareHandler::$seen = null;

    Converse::bot('aware')->connection('telegram')->handledBy(BotAwareHandler::class);
    Converse::incoming('aware', botMessage(['isMention' => true]));

    expect(BotAwareHandler::$seen)->toBe('aware');
});

it('resolves the application user for the event being handled', function () {
    BotAwareHandler::$resolved = null;

    Converse::resolveUsersUsing(fn (Author $author, string $connection) => new GenericUser(['id' => "{$connection}:{$author->id}"]));
    Converse::bot('aware')->connection('telegram')->handledBy(BotAwareHandler::class);
    Converse::incoming('aware', botMessage(['isMention' => true]));

    expect(BotAwareHandler::$resolved)->toBe('telegram:U1');
});
