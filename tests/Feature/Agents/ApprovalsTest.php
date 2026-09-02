<?php

declare(strict_types=1);

use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    $this->converse = Converse::fake();
});

it('requests approval and resumes it for the original user', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    $card = $this->converse->sent[0]['content'];

    expect($card)->toBeInstanceOf(Card::class);
    $actions = $card->children[1];

    expect($actions)->toBeInstanceOf(Actions::class);

    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        actionId: AgentRunner::APPROVE_ACTION,
        user: new User('U1'),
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

it('refuses an approval resumed by another user', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    $card = $this->converse->sent[0]['content'];

    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1', 'T1'),
        actionId: AgentRunner::APPROVE_ACTION,
        user: new User('U2'),
        value: $card->children[1]->children[0]->value,
    ));

    $this->converse->assertSent('This approval request is invalid or has expired.');

    expect($this->converse->sent)->toHaveCount(2);
});

it('lets anyone answer an approval that a schedule started', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('slack');

    Converse::registered('support')->thread('slack', 'C1')->ask('Clean up the old deployments.');

    $card = $this->converse->sent[0]['content'];

    Converse::incoming('support', new Action(
        threadId: new ThreadId('slack', 'C1'),
        actionId: AgentRunner::APPROVE_ACTION,
        user: new User('U9'),
        value: $card->children[1]->children[0]->value,
    ));

    $this->converse->assertSent('Deployment deleted.');
});

it('keeps the approval usable when the resumed run fails', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $failing = true;

    Converse::agent('support', function () use (&$failing): ApprovalAgent {
        return $failing ? new UnavailableApprovalAgent : new ApprovalAgent;
    })->connection('telegram');

    Converse::incoming('support', new Message($threadId, 'hello', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $approval = new Action(
        threadId: $threadId,
        actionId: AgentRunner::APPROVE_ACTION,
        user: new User('U1'),
        value: $this->converse->sent[0]['content']->children[1]->children[0]->value,
        id: 'A1',
    );

    expect(fn () => Converse::incoming('support', $approval))
        ->toThrow(RuntimeException::class, 'provider unavailable');

    $failing = false;

    Converse::incoming('support', $approval);

    $this->converse->assertSent('Deployment deleted.');

    expect($this->converse->sent)->toHaveCount(2);
});

class UnavailableApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return $prompt instanceof Decisions
            ? throw new RuntimeException('provider unavailable')
            : parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}
