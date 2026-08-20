<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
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

    expect($this->converse->streamed)->toBeEmpty();

    expect(SupportAgent::$instances)->toBe(2);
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

it('starts memory once and continues the mapped AI conversation owned by the thread', function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];

    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));
    Converse::incoming('support', agentMessage(['isDirectMessage' => true, 'text' => 'again']));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one'])
        ->and(MemoryAgent::$participants)->each->toBeInstanceOf(ThreadModel::class)
        ->and(MemoryAgent::$participants[0]->external_id->encode())->toBe('telegram:C1:T1')
        ->and(MemoryAgent::$participants[1]->id)->toBe(MemoryAgent::$participants[0]->id);
});

it('scopes the thread participant to the connection the message arrived on', function (): void {
    MemoryAgent::$participants = [];

    Converse::agent('support', MemoryAgent::class)->connection('telegram', 'slack');

    Converse::incoming('support', agentMessage([
        'threadId' => new ThreadId('slack', 'C1', 'T1'),
        'isDirectMessage' => true,
    ]));

    expect(MemoryAgent::$participants[0]->external_id->encode())->toBe('slack:C1:T1');
});

it('steers an in-flight run when a new message arrives', function (): void {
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
        ->and(app(ConversationStore::class)->pendingMessages('support', $threadId))->toBe([]);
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
        ->and($this->converse->edited[0]['content']->title)->toBe('Approved tool request');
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
