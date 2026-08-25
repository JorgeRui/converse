<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    $this->converse = Converse::fake();
});

it('starts memory with an opaque participant and continues the conversation mapped to the thread', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        isDirectMessage: true,
    ));
    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'again',
        new Author('U1'),
        isDirectMessage: true,
    ));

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

    Converse::incoming('support', new Message(
        $threadId,
        'hello',
        new Author('U1'),
        isDirectMessage: true,
        id: 'M1',
    ));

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

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T2'),
        'This belongs to another topic.',
        new Author('U3', name: 'Sam'),
        id: 'M0',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        'The deployment failed in production.',
        new Author('U2', name: 'Taylor'),
        id: 'M1',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        '@support can you help?',
        new Author('U1', name: 'Alex'),
        isMention: true,
        id: 'M2',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        'It is still failing.',
        new Author('U1', name: 'Alex'),
        id: 'M3',
    ));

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

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'This belongs to a forum topic.',
        new Author('U1'),
        id: 'M1',
    ));

    Converse::incoming('support', new Message(
        $root,
        'This belongs to the group root.',
        new Author('U1'),
        id: 'M2',
    ));

    Converse::incoming('support', new Message(
        $root,
        '@support help with the root conversation',
        new Author('U1'),
        isMention: true,
        id: 'M3',
    ));

    expect(MemoryAgent::$prompts[0])
        ->toContain('This belongs to the group root.')
        ->not->toContain('This belongs to a forum topic.');
});

it('retains every author in the first queued memory turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $bot = Converse::agent('support', MemoryAgent::class)->connection('telegram');
    $manager = app(ConcurrencyManager::class);

    $manager->enqueue($bot, new Message(
        $threadId,
        'First report',
        new Author('U1', name: 'Alex'),
        isDirectMessage: true,
        id: 'M1',
    ));
    $manager->enqueue($bot, new Message(
        $threadId,
        'Second report',
        new Author('U2', name: 'Taylor'),
        isDirectMessage: true,
        id: 'M2',
    ));

    new ProcessPendingMessages('support', $threadId)->handle($manager);
    new ProcessPendingMessages('support', $threadId, 1)->handle($manager);

    [, $json] = explode("\n\n", MemoryAgent::$prompts[0], 2);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['history'])->toBeEmpty()
        ->and(collect($payload['current_messages'])->pluck('content')->all())->toBe(['First report', 'Second report'])
        ->and(collect($payload['current_messages'])->pluck('author.name')->all())->toBe(['Alex', 'Taylor']);
});
