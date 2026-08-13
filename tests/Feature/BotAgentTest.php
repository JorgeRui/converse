<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Laravel\Converse\Action;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

function agentMessage(array $overrides = []): Message
{
    return new Message(
        threadId: $overrides['threadId'] ?? new ThreadId('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        author: $overrides['author'] ?? new Author('U1'),
        isMention: $overrides['isMention'] ?? false,
        isDirectMessage: $overrides['isDirectMessage'] ?? false,
    );
}

beforeEach(function (): void {
    SupportAgent::$instances = 0;
    SupportAgent::fake(['Hello!', 'Welcome back!']);

    $this->converse = Converse::fake();
    DirectMessageHandler::$callback = null;
    FallbackHandler::$callback = null;
    MessageHandler::$callback = null;
});

it('prefers a catch-all message handler over the agent', function (): void {
    $handled = false;
    MessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::bot('support', MessageHandler::class)
        ->connection('telegram')
        ->agent(SupportAgent::class);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('registers an agent class as the bot handler', function (): void {
    Converse::bot('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    SupportAgent::assertPrompted('hello');

    expect(Converse::bot('support')->agentResolver())->toBe(SupportAgent::class);
});

it('accepts multiple drivers and routes direct messages to a fresh agent', function (): void {
    Converse::bot('support')
        ->connection('slack', 'telegram', 'discord')
        ->agent(SupportAgent::class);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));
    Converse::incoming('support', agentMessage(['isDirectMessage' => true, 'text' => 'again']));

    SupportAgent::assertPrompted('hello');
    SupportAgent::assertPrompted('again');

    $this->converse->assertStreamed('Hello!');

    expect(SupportAgent::$instances)->toBe(2);
});

it('routes mentions to the agent and subscribes subsequent messages', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::bot('support')->connection('telegram')->agent(SupportAgent::class);

    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'isMention' => true]));
    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'text' => 'follow up']));

    SupportAgent::assertPrompted('hello');
    SupportAgent::assertPrompted('follow up');

    expect(app(ThreadStore::class)->isSubscribed($threadId, 'support'))->toBeTrue();
});

it('allows automatic mention subscriptions to be disabled', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::bot('support')->connection('telegram')->agent(SupportAgent::class, subscribe: false);

    Converse::incoming('support', agentMessage(['threadId' => $threadId, 'isMention' => true]));

    expect(app(ThreadStore::class)->isSubscribed($threadId))->toBeFalse();
});

it('prefers explicit handlers over the agent fallback', function (): void {
    $handled = false;
    DirectMessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram')
        ->agent(SupportAgent::class);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('runs the fallback only when the agent does not handle the message', function (): void {
    $handled = false;
    FallbackHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::bot('support', FallbackHandler::class)
        ->connection('telegram')
        ->agent(SupportAgent::class);

    Converse::incoming('support', agentMessage());

    expect($handled)->toBeTrue();

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    SupportAgent::assertPrompted('hello');
});

it('resolves tenant-specific agents from a closure', function (): void {
    Converse::bot('support')
        ->connection('telegram')
        ->agent(fn (Message $message, Thread $thread): SupportAgent => new SupportAgent);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    SupportAgent::assertPrompted('hello');
});

it('injects the identified user into an agent closure', function (): void {
    $identified = new User;
    $resolved = null;

    Converse::resolveUsersUsing(fn (): User => $identified);
    Converse::bot('support')
        ->connection('telegram')
        ->agent(function (User $user) use (&$resolved): SupportAgent {
            $resolved = $user;

            return new SupportAgent;
        });

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($resolved)->toBe($identified);
});

it('injects null into an agent closure for an unidentified author', function (): void {
    $resolved = new User;

    Converse::bot('support')
        ->connection('telegram')
        ->agent(function (?User $user) use (&$resolved): SupportAgent {
            $resolved = $user;

            return new SupportAgent;
        });

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    expect($resolved)->toBeNull();
});

it('starts memory once and continues the mapped AI conversation', function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];

    Converse::resolveUsersUsing(fn (): User => new User);
    Converse::bot('support')->connection('telegram')->agent(MemoryAgent::class);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));
    Converse::incoming('support', agentMessage(['isDirectMessage' => true, 'text' => 'again']));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one']);
});

it('requests approval and resumes it only for the original participant', function (): void {
    Converse::resolveUsersUsing(fn (): User => new User);
    Converse::bot('support')->connection('telegram')->agent(ApprovalAgent::class);

    Converse::incoming('support', agentMessage(['isDirectMessage' => true]));

    $card = $this->converse->sent[0]['content'];

    expect($card)->toBeInstanceOf(Card::class);

    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        actionId: AgentRunner::APPROVE_ACTION,
        author: new Author('U1'),
        value: $card->actions[0]->value,
    ));

    $this->converse->assertStreamed('Deployment deleted.');

    expect($this->converse->edited)->toHaveCount(1)
        ->and($this->converse->edited[0]['content'])->toBeInstanceOf(Card::class)
        ->and($this->converse->edited[0]['content']->title)->toBe('Approved tool request');
});
