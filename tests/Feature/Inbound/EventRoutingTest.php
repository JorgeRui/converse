<?php

declare(strict_types=1);

use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesEvents;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

class RoutingHandler implements HandlesActions, HandlesCommands, HandlesDirectMessages, HandlesMentions, HandlesMessages, HandlesReactions, HandlesSubscribedMessages
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleDirectMessage(Message $message): void
    {
        self::$handled[] = 'dm';
    }

    public function handleSubscribedMessage(Message $message): void
    {
        self::$handled[] = 'subscribed';
    }

    public function handleMention(Message $message): void
    {
        self::$handled[] = 'mention';
    }

    public function handleMessage(Message $message): void
    {
        self::$handled[] = 'message:'.$message->text;
    }

    public function handleAction(Action $action): void
    {
        self::$handled[] = 'action:'.$action->actionId;
    }

    public function handleReaction(Reaction $reaction): void
    {
        self::$handled[] = 'reaction:'.$reaction->emoji;
    }

    public function handleCommand(Command $command): void
    {
        self::$handled[] = 'command:'.$command->command;
    }
}

class FallbackRoutingHandler implements HandlesFallback
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleFallback(BotEvent $event): void
    {
        self::$handled[] = $event::class;
    }
}

class ActionFallbackRoutingHandler implements HandlesActions, HandlesFallback
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleAction(Action $action): void
    {
        self::$handled[] = 'action';
    }

    public function handleFallback(BotEvent $event): void
    {
        self::$handled[] = 'fallback';
    }
}

class GlobalRoutingHandler implements HandlesEvents, HandlesMessages
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handle(BotEvent $event): void
    {
        self::$handled[] = 'event:'.$event::class;
    }

    public function handleMessage(Message $message): void
    {
        self::$handled[] = 'message';
    }
}

class GlobalFallbackRoutingHandler implements HandlesEvents, HandlesFallback
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handle(BotEvent $event): void
    {
        self::$handled[] = 'event';
    }

    public function handleFallback(BotEvent $event): void
    {
        self::$handled[] = 'fallback';
    }
}

function message(array $overrides = []): Message
{
    return new Message(
        threadId: $overrides['threadId'] ?? new ThreadId('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        author: $overrides['author'] ?? new Author('U1'),
        sentAt: new DateTimeImmutable,
        isMention: $overrides['isMention'] ?? false,
        isDirectMessage: $overrides['isDirectMessage'] ?? false,
    );
}

beforeEach(function (): void {
    Converse::fake();

    RoutingHandler::$handled = [];
    FallbackRoutingHandler::$handled = [];
    ActionFallbackRoutingHandler::$handled = [];
    GlobalRoutingHandler::$handled = [];
    GlobalFallbackRoutingHandler::$handled = [];

    Converse::bot('support', RoutingHandler::class)
        ->connection('telegram');
});

it('routes direct messages ahead of everything else', function (): void {
    Converse::incoming('support', message(['isDirectMessage' => true, 'isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['dm']);
});

it('routes subscribed threads ahead of mentions', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');
    app(ConversationStore::class)->subscribe($threadId, 'support');

    Converse::incoming('support', message(['threadId' => $threadId, 'isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['subscribed']);
});

it('routes agent approval action names for bots without agents', function (): void {
    Converse::incoming('support', new Action(
        new ThreadId('telegram', 'C1'),
        AgentRunner::APPROVE_ACTION,
        new Author('U1'),
    ));

    expect(RoutingHandler::$handled)->toBe(['action:'.AgentRunner::APPROVE_ACTION]);
});

it('routes mentions ahead of general messages', function (): void {
    Converse::incoming('support', message(['isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['mention']);
});

it('routes general messages to the message handler', function (): void {
    Converse::incoming('support', message(['text' => 'deploy api']));

    expect(RoutingHandler::$handled)->toBe(['message:deploy api']);
});

it('routes event categories to their handler methods', function (): void {
    $threadId = new ThreadId('telegram', 'C1');

    Converse::incoming('support', new Action($threadId, 'approve-refund', new Author('U1')));
    Converse::incoming('support', new Reaction($threadId, 'thumbs_up', new Author('U1')));
    Converse::incoming('support', new Command($threadId, 'status', new Author('U1')));

    expect(RoutingHandler::$handled)->toBe([
        'action:approve-refund',
        'reaction:thumbs_up',
        'command:status',
    ]);
});

it('routes events without a category handler to the fallback', function (): void {
    Converse::bot('fallback', FallbackRoutingHandler::class)
        ->connection('telegram');

    Converse::incoming('fallback', message());
    Converse::incoming('fallback', new Action(new ThreadId('telegram', 'C1'), 'unknown', new Author('U1')));
    Converse::incoming('fallback', new Reaction(new ThreadId('telegram', 'C1'), 'wave', new Author('U1')));
    Converse::incoming('fallback', new Command(new ThreadId('telegram', 'C1'), 'unknown', new Author('U1')));

    expect(FallbackRoutingHandler::$handled)->toBe([
        Message::class,
        Action::class,
        Reaction::class,
        Command::class,
    ]);
});

it('prefers category handlers over the fallback handler', function (): void {
    Converse::bot('fallback', ActionFallbackRoutingHandler::class)
        ->connection('telegram');

    Converse::incoming('fallback', new Action(
        threadId: new ThreadId('telegram', 'C1'),
        actionId: 'approve-refund',
        author: new Author('U1'),
    ));

    expect(ActionFallbackRoutingHandler::$handled)->toBe(['action']);
});

it('never dispatches the bot own messages', function (): void {
    Converse::incoming('support', message([
        'isDirectMessage' => true,
        'author' => new Author('B1', isBot: true, isCurrentBot: true),
    ]));

    expect(RoutingHandler::$handled)->toBeEmpty();
});

it('dispatches messages from other bots', function (): void {
    Converse::incoming('support', message([
        'isDirectMessage' => true,
        'author' => new Author('B2', isBot: true),
    ]));

    expect(RoutingHandler::$handled)->toBe(['dm']);
});

it('does not run the global handler when specialized routing handles the event', function (): void {
    Converse::bot('global', GlobalRoutingHandler::class)->connection('telegram');

    Converse::incoming('global', message());

    expect(GlobalRoutingHandler::$handled)->toBe(['message']);
});

it('routes events without specialized handlers to the global handler', function (): void {
    Converse::bot('global', GlobalRoutingHandler::class)->connection('telegram');
    $updated = new MessageUpdated(message(['text' => 'updated']));
    $deleted = new MessageDeleted(new ThreadId('telegram', 'C1', 'T1'), '42', new Author('U1'));

    Converse::incoming('global', $updated);
    Converse::incoming('global', $deleted);

    expect(GlobalRoutingHandler::$handled)->toBe([
        'event:'.MessageUpdated::class,
        'event:'.MessageDeleted::class,
    ]);
});

it('prefers the global handler over the final fallback', function (): void {
    Converse::bot('global-fallback', GlobalFallbackRoutingHandler::class)->connection('telegram');

    Converse::incoming('global-fallback', new Action(new ThreadId('telegram', 'C1'), 'unknown', new Author('U1')));

    expect(GlobalFallbackRoutingHandler::$handled)->toBe(['event']);
});

it('does not globally or specially dispatch current bot message updates', function (): void {
    Converse::bot('global', GlobalRoutingHandler::class)->connection('telegram');
    $updated = new MessageUpdated(message([
        'author' => new Author('B1', isBot: true, isCurrentBot: true),
    ]));

    Converse::incoming('global', $updated);

    expect(GlobalRoutingHandler::$handled)->toBeEmpty();
});
