<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Laravel\Converse\Action;
use Laravel\Converse\Attributes\Debounce;
use Laravel\Converse\Attributes\StoresAttachments;
use Laravel\Converse\Attributes\SubscribesToMentions;
use Laravel\Converse\Author;
use Laravel\Converse\Bot;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\ThreadId;

#[Debounce(250)]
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
        self::$resolved = $message->user()?->getAuthIdentifier();
    }
}

#[Debounce(-1)]
class InvalidDebounceHandler extends BotAwareHandler {}

#[StoresAttachments(disk: 'archive')]
#[SubscribesToMentions]
class ArchivingHandler extends BotAwareHandler {}

#[StoresAttachments(disk: 'elsewhere')]
class ConflictingArchivingHandler implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void {}
}

class ActionHandler implements HandlesActions
{
    public function handleAction(Action $action): void
    {
        SupportBot::$handled[] = 'separate-action:'.$action->actionId;
    }
}

#[Debounce(250)]
class DirectMessageHandler implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void {}
}

#[Debounce(500)]
class ConflictingDebounceHandler implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void {}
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

beforeEach(function (): void {
    Converse::fake();

    SupportBot::$handled = [];

    Converse::bot('support', SupportBot::class)->connection('telegram');
});

it('configures the handler when defining the bot', function (): void {
    expect(Converse::bot('support')->debounceMilliseconds())->toBe(250)
        ->and(method_exists(Converse::bot('support'), 'handledBy'))->toBeFalse();
});

it('allows fluent configuration to override handler attributes', function (): void {
    expect(Converse::bot('support')->debounce(0)->debounceMilliseconds())->toBe(0);
});

it('requires a non-negative handler debounce', function (): void {
    Converse::bot('invalid', InvalidDebounceHandler::class);
})->throws(InvalidArgumentException::class, 'Concurrency debounce must be a non-negative integer');

it('rejects a different handler for an existing bot', function (): void {
    Converse::bot('support', BotAwareHandler::class);
})->throws(LogicException::class, 'already been registered with a different handler');

it('composes handlers that own different routing slots', function (): void {
    Converse::bot('composed', BotAwareHandler::class, ActionHandler::class)->connection('telegram');

    Converse::incoming('composed', new Action(new ThreadId('telegram', 'C1', 'T1'), 'approve', new Author('U1')));

    expect(SupportBot::$handled)->toBe(['separate-action:approve']);
});

it('rejects handlers that own the same routing slot', function (): void {
    Converse::bot('duplicate', SupportBot::class, BotAwareHandler::class);
})->throws(LogicException::class, 'multiple handlers for routing slot [mention]');

it('accepts matching debounce attributes across handlers', function (): void {
    $bot = Converse::bot('matching-debounce', SupportBot::class, DirectMessageHandler::class);

    expect($bot->debounceMilliseconds())->toBe(250);
});

it('rejects conflicting debounce attributes across handlers', function (): void {
    Converse::bot('conflicting-debounce', SupportBot::class, ConflictingDebounceHandler::class);
})->throws(LogicException::class, 'conflicting debounce attributes');

it('routes each event to the contract method the handler implements', function (): void {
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

it('routes any command to the catch-all rather than requiring registration by name', function (): void {
    Converse::incoming('support', new Command(new ThreadId('telegram', 'C1', 'T1'), 'anything', new Author('U1')));

    expect(SupportBot::$handled)->toBe(['command:anything']);
});

it('falls back for events the handler has no contract for', function (): void {
    Converse::incoming('support', botMessage());

    expect(SupportBot::$handled)->toBe(['fallback:'.Message::class]);
});

it('resolves the thread from an event that was never routed', function (): void {
    Converse::bot('lazy')->connection('telegram');

    $message = botMessage();

    expect($message->thread()->threadId->channel)->toBe('C1');
});

it('injects the bot into a handler class constructor', function (): void {
    BotAwareHandler::$seen = null;

    Converse::bot('aware', BotAwareHandler::class)->connection('telegram');
    Converse::incoming('aware', botMessage(['isMention' => true]));

    expect(BotAwareHandler::$seen)->toBe('aware');
});

it('resolves the application user for the event being handled', function (): void {
    BotAwareHandler::$resolved = null;

    Converse::resolveUsersUsing(fn (Author $author, string $connection): GenericUser => new GenericUser(['id' => "{$connection}:{$author->id}"]));
    Converse::bot('aware', BotAwareHandler::class)->connection('telegram');
    Converse::incoming('aware', botMessage(['isMention' => true]));

    expect(BotAwareHandler::$resolved)->toBe('telegram:U1');
});

it('reads attachment storage from the handler attribute', function (): void {
    $bot = Converse::bot('archiving', ArchivingHandler::class);

    expect($bot->storesAttachments())->toBeTrue()
        ->and($bot->attachmentDisk())->toBe('archive')
        ->and($bot->subscribesToMentions())->toBeTrue();
});

it('allows fluent configuration to override the attachment attribute', function (): void {
    expect(Converse::bot('archiving')->storeAttachments('other')->attachmentDisk())->toBe('other');
});

it('rejects conflicting attachment attributes across handlers', function (): void {
    Converse::bot('conflicting-attachments', ArchivingHandler::class, ConflictingArchivingHandler::class);
})->throws(LogicException::class, 'conflicting attachment attributes');

it('falls back to the configured attachment disk', function (): void {
    config()->set('converse.attachments.disk', 'archive');

    $bot = Converse::bot('configured', DirectMessageHandler::class);

    expect($bot->storesAttachments())->toBeTrue()
        ->and($bot->attachmentDisk())->toBe('archive');
});
