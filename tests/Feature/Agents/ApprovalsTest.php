<?php

declare(strict_types=1);

use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    $this->converse = Converse::fake();
});

it('requests approval and resumes it for the original author', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        isDirectMessage: true,
    ));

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

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        isDirectMessage: true,
    ));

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
