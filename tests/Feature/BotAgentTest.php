<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\Tests\Fixtures\SteerAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

function agentMessage(array $overrides = []): Message
{
    return new Message(
        threadId: $overrides['threadId'] ?? new ThreadId('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        author: $overrides['author'] ?? new Author('U1'),
        isMention: $overrides['isMention'] ?? false,
        isDirectMessage: $overrides['isDirectMessage'] ?? false,
        id: $overrides['id'] ?? null,
    );
}

beforeEach(function (): void {
    SupportAgent::$instances = 0;
    SupportAgent::fake(['Hello!', 'Welcome back!']);
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];

    $this->converse = Converse::fake();
    DirectMessageHandler::$callback = null;
    FallbackHandler::$callback = null;
    MessageHandler::$callback = null;
    ReactionHandler::$handled = [];
    SteerAgent::$prompts = [];
    SteerAgent::$midStream = null;
});

it('rejects an agent class on a classic bot', function (): void {
    Converse::bot('support', SupportAgent::class);
})->throws(LogicException::class, 'may not register an agent');

it('rejects an agent closure on a classic bot', function (): void {
    Converse::bot('support', fn (): SupportAgent => new SupportAgent);
})->throws(LogicException::class, 'may not register an agent');

it('prefers a catch-all message handler over the agent', function (): void {
    $handled = false;
    MessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class, MessageHandler::class)
        ->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('prefers explicit handlers over the agent', function (): void {
    $handled = false;
    DirectMessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class, DirectMessageHandler::class)
        ->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('runs the fallback only when the agent does not handle the message', function (): void {
    $handled = false;
    FallbackHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class, FallbackHandler::class)
        ->connection('telegram');

    Converse::incoming('support', agentMessage());

    expect($handled)->toBeTrue();

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    SupportAgent::assertPrompted('hello');
});

it('accepts multiple drivers and answers direct messages with one complete message', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->connection('slack', 'telegram', 'whatsapp');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));
    Converse::incoming('support', agentMessage(['isDirectMessage' => true, 'text' => 'again']));

    SupportAgent::assertPrompted('hello');
    SupportAgent::assertPrompted('again');

    $this->converse->assertSent('Hello!');

    expect($this->converse->streamed)->toBeEmpty()
        ->and(SupportAgent::$instances)->toBe(2);
});

it('runs the agent on mentions without subscribing the thread', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'isMention' => true]));

    SupportAgent::assertPrompted('hello');

    expect(app(ConversationStore::class)->isSubscribed($threadId, 'support'))->toBeFalse();

    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'text' => 'follow up']));

    SupportAgent::assertNotPrompted('follow up');
});

it('subscribes mentioned threads when opted in', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SupportAgent::class)->connection('telegram')->subscribeMentions();

    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'isMention' => true]));

    expect(app(ConversationStore::class)->isSubscribed($threadId, 'support'))->toBeTrue();
});

it('drops plain channel messages by default', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage());

    SupportAgent::assertNeverPrompted();
    $this->converse->assertNothingSent();
});

it('drops reactions and actions by default', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', new Reaction(new ThreadId('telegram', 'C1', 'T1'), '👍', new Author('U1')));

    SupportAgent::assertNeverPrompted();
});

it('routes subscribed follow-ups when mention subscriptions are opted in', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->connection('telegram')
        ->subscribeMentions();

    Converse::incoming('support', agentMessage(['isMention' => true]));
    Converse::incoming('support', agentMessage(['text' => 'follow up']));

    SupportAgent::assertPrompted('follow up');
});

it('handles reactions manually through a handler class', function (): void {
    Converse::agent('support', SupportAgent::class, ReactionHandler::class)->connection('telegram');

    Converse::incoming('support', new Reaction(new ThreadId('telegram', 'C1', 'T1'), '👍', new Author('U1')));

    expect(ReactionHandler::$handled)->toHaveCount(1);

    SupportAgent::assertNeverPrompted();
});

it('updates the typing status while running', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($this->converse->typings)->not->toBeEmpty()
        ->and($this->converse->typings[0]['status'])->toBeNull();
});

it('resolves tenant-specific agents from a closure', function (): void {
    Converse::agent('support', fn (Message $message, Thread $thread): SupportAgent => new SupportAgent)
        ->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    SupportAgent::assertPrompted('hello');
});

it('injects the identified user into an agent closure', function (): void {
    $identified = new User;
    $resolved = null;

    Converse::resolveUsersUsing(fn (): User => $identified);
    Converse::agent('support', function (User $user) use (&$resolved): SupportAgent {
        $resolved = $user;

        return new SupportAgent;
    })->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($resolved)->toBe($identified);
});

it('injects null into an agent closure for an unidentified author', function (): void {
    $resolved = new User;

    Converse::agent('support', function (?User $user) use (&$resolved): SupportAgent {
        $resolved = $user;

        return new SupportAgent;
    })->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($resolved)->toBeNull();
});

it('starts memory with an opaque participant and continues the conversation mapped to the thread', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));
    Converse::incoming('support', agentMessage(['isDirectMessage' => true, 'text' => 'again']));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one'])
        ->and(MemoryAgent::$participants[0])->toBeInstanceOf(AgentParticipant::class)
        ->and(MemoryAgent::$participants[0]->id)->not->toBeEmpty()
        ->and(MemoryAgent::$participants[1])->toBeNull()
        ->and(app(ConversationStore::class)->agentConversation('support', new ThreadId('telegram', 'C1', 'T1')))->toBe('conversation-one');
});

it('persists an opaque integer participant through the Laravel AI conversation store', function (): void {
    PersistentMemoryAgent::fake(['Remembered']);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', PersistentMemoryAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));

    $conversationId = app(ConversationStore::class)->agentConversation('support', $threadId);
    $conversation = DB::table('agent_conversations')->sole();

    expect($conversationId)->toBe($conversation->id)
        ->and($conversation->participant_type)->toBe(AgentParticipant::class)
        ->and($conversation->participant_id)->toBeInt()->toBeGreaterThan(0)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(2);
});

it('bootstraps remembered agents from locally observed thread history once', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', MemoryAgent::class)
        ->connection('telegram')
        ->subscribeMentions();

    Converse::incoming('support', agentMessage([
        'threadId' => new ThreadId('telegram', 'C1', 'T2'),
        'text' => 'This belongs to another topic.',
        'author' => new Author('U3', name: 'Sam'),
        'id' => 'M0',
    ]));

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => 'The deployment failed in production.',
        'author' => new Author('U2', name: 'Taylor'),
        'id' => 'M1',
    ]));

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => '@support can you help?',
        'author' => new Author('U1', name: 'Alex'),
        'isMention' => true,
        'id' => 'M2',
    ]));

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => 'It is still failing.',
        'author' => new Author('U1', name: 'Alex'),
        'id' => 'M3',
    ]));

    expect(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain('The deployment failed in production.')
        ->and(substr_count(MemoryAgent::$prompts[0], '@support can you help?'))->toBe(1)
        ->and(MemoryAgent::$prompts[0])->toContain('"role":"user"')
        ->and(MemoryAgent::$prompts[0])->toContain('"name":"Taylor"')
        ->and(MemoryAgent::$prompts[0])->not->toContain('This belongs to another topic.')
        ->and(MemoryAgent::$prompts[1])->toBe('It is still failing.')
        ->and(MemoryAgent::$continued)->toContain('conversation-one');
});

it('keeps Telegram root history separate from forum topics', function (): void {
    $root = new ThreadId('telegram', 'C1');

    Converse::agent('support', MemoryAgent::class)
        ->connection('telegram')
        ->subscribeMentions();

    Converse::incoming('support', agentMessage([
        'threadId' => new ThreadId('telegram', 'C1', 'T1'),
        'text' => 'This belongs to a forum topic.',
        'id' => 'M1',
    ]));

    Converse::incoming('support', agentMessage([
        'threadId' => $root,
        'text' => 'This belongs to the group root.',
        'id' => 'M2',
    ]));

    Converse::incoming('support', agentMessage([
        'threadId' => $root,
        'text' => '@support help with the root conversation',
        'isMention' => true,
        'id' => 'M3',
    ]));

    expect(MemoryAgent::$prompts[0])
        ->toContain('This belongs to the group root.')
        ->not->toContain('This belongs to a forum topic.');
});

it('retains every author in the first queued memory turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $bot = Converse::agent('support', MemoryAgent::class)->connection('telegram');
    $manager = app(ConcurrencyManager::class);

    $manager->enqueue($bot, agentMessage([
        'threadId' => $threadId,
        'text' => 'First report',
        'author' => new Author('U1', name: 'Alex'),
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));
    $manager->enqueue($bot, agentMessage([
        'threadId' => $threadId,
        'text' => 'Second report',
        'author' => new Author('U2', name: 'Taylor'),
        'isDirectMessage' => true,
        'id' => 'M2',
    ]));

    new ProcessPendingMessages('support', $threadId)->handle($manager);
    new ProcessPendingMessages('support', $threadId, 1)->handle($manager);

    [, $json] = explode("\n\n", MemoryAgent::$prompts[0], 2);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['history'])->toBeEmpty()
        ->and(collect($payload['current_messages'])->pluck('content')->all())->toBe(['First report', 'Second report'])
        ->and(collect($payload['current_messages'])->pluck('author.name')->all())->toBe(['Alex', 'Taylor']);
});

it('steers an in-flight run when a queued message arrives', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SteerAgent::class)->connection('telegram');

    SteerAgent::$midStream = function () use ($threadId): void {
        Converse::incoming('support', agentMessage([
            'threadId' => $threadId,
            'text' => 'actually, cancel that',
            'isDirectMessage' => true,
            'id' => 'M2',
        ]));

        usleep(1_050_000);
    };

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => 'delete the deployment',
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));

    expect(SteerAgent::$prompts)->toBe([
        'delete the deployment',
        "delete the deployment\n\nactually, cancel that",
    ]);

    $this->converse->assertSent('Part done');

    expect($this->converse->sent)->toHaveCount(1)
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('ignores a duplicate delivery of the message a run is answering', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SteerAgent::class)->connection('telegram');

    SteerAgent::$midStream = function () use ($threadId): void {
        Converse::incoming('support', agentMessage([
            'threadId' => $threadId,
            'text' => 'deploy it',
            'isDirectMessage' => true,
            'id' => 'M1',
        ]));
    };

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => 'deploy it',
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));

    expect(SteerAgent::$prompts)->toBe(['deploy it'])
        ->and($this->converse->sent)->toHaveCount(1)
        ->and(MessageModel::query()->where('role', 'user')->count())->toBe(1);
});

it('keeps the agent conversation when a steer lands after the run', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $arrived = false;

    Converse::agent('support', function () use ($threadId, &$arrived): MemoryAgent {
        if (! $arrived) {
            $arrived = true;

            Converse::incoming('support', agentMessage([
                'threadId' => $threadId,
                'text' => 'and hurry',
                'isDirectMessage' => true,
                'id' => 'M2',
            ]));
        }

        return new MemoryAgent;
    })->connection('telegram');

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => 'ship it',
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one'])
        ->and(end(MemoryAgent::$prompts))->toBe("ship it\n\nand hurry")
        ->and($this->converse->sent)->toHaveCount(1);
});

it('answers a burst of rapid messages once', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $next = 2;

    Converse::agent('support', function () use ($threadId, &$next): SteerAgent {
        if ($next <= 8) {
            Converse::incoming('support', agentMessage([
                'threadId' => $threadId,
                'text' => (string) $next,
                'isDirectMessage' => true,
                'id' => 'M'.$next++,
            ]));
        }

        return new SteerAgent;
    })->connection('telegram');

    Converse::incoming('support', agentMessage([
        'threadId' => $threadId,
        'text' => '1',
        'isDirectMessage' => true,
        'id' => 'M1',
    ]));

    $this->converse->assertSent('Part done');

    expect($this->converse->sent)->toHaveCount(1)
        ->and(SteerAgent::$prompts)->toHaveCount(8)
        ->and(end(SteerAgent::$prompts))->toBe(implode("\n\n", range(1, 8)))
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Processed)->count())->toBe(8)
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('requests approval and resumes it for the original author', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    $card = $this->converse->sent[0]['content'];

    expect($card)->toBeInstanceOf(Card::class);
    $actions = $card->children[1];

    expect($actions)->toBeInstanceOf(Actions::class);

    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        actionId: AgentRunner::APPROVE_ACTION,
        author: new Author('U1'),
        value: $actions->children[0]->value,
    ));

    $this->converse->assertSent('Deployment deleted.');

    expect($this->converse->edited)->toHaveCount(1)
        ->and($this->converse->edited[0]['content'])->toBeInstanceOf(Card::class)
        ->and($this->converse->edited[0]['content']->title)->toBe('Approved tool request')
        ->and(MemoryAgent::$participants)->toHaveCount(2)
        ->and(MemoryAgent::$participants[0])->toBeInstanceOf(AgentParticipant::class)
        ->and(MemoryAgent::$participants[1]->id)->toBe(MemoryAgent::$participants[0]->id);
});

it('refuses an approval resumed by another author', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    $card = $this->converse->sent[0]['content'];

    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        actionId: AgentRunner::APPROVE_ACTION,
        author: new Author('U2'),
        value: $card->children[1]->children[0]->value,
    ));

    $this->converse->assertSent('This approval request is invalid or has expired.');

    expect($this->converse->sent)->toHaveCount(2);
});
