<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\Tools\GetMessages;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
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

it('starts memory with an opaque participant and continues the conversation mapped to the thread', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));
    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'again',
        new Author('U1'),
        new DateTimeImmutable,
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
        new DateTimeImmutable,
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

it('prompts remembered agents with plain message text and no history payload', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', MemoryAgent::class)
        ->connection('telegram')
        ->subscribeMentions();

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T2'),
        'This belongs to another topic.',
        new Author('U3', name: 'Sam'),
        new DateTimeImmutable,
        id: 'M0',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        'The deployment failed in production.',
        new Author('U2', name: 'Taylor'),
        new DateTimeImmutable,
        id: 'M1',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        '@support can you help?',
        new Author('U1', name: 'Alex'),
        new DateTimeImmutable,
        isMention: true,
        id: 'M2',
    ));

    Converse::incoming('support', new Message(
        $threadId,
        'It is still failing.',
        new Author('U1', name: 'Alex'),
        new DateTimeImmutable,
        id: 'M3',
    ));

    expect(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain("<content>\n@support can you help?\n</content>")
        ->and(MemoryAgent::$prompts[1])->toContain("<content>\nIt is still failing.\n</content>")
        ->and(MemoryAgent::$continued)->toContain('conversation-one');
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
        new DateTimeImmutable,
        isDirectMessage: true,
        id: 'M1',
    ));
    $manager->enqueue($bot, new Message(
        $threadId,
        'Second report',
        new Author('U2', name: 'Taylor'),
        new DateTimeImmutable,
        isDirectMessage: true,
        id: 'M2',
    ));

    new ProcessPendingMessages('support', $threadId)->handle($manager);
    new ProcessPendingMessages('support', $threadId, 1)->handle($manager);

    expect(MemoryAgent::$prompts[0])->toBe(<<<'TEXT'
    <message>
    sender_type: user
    sender_id: U1
    sender_name: Alex
    message_id: M1
    <content>
    First report
    </content>
    </message>

    <message>
    sender_type: user
    sender_id: U2
    sender_name: Taylor
    message_id: M2
    <content>
    Second report
    </content>
    </message>
    TEXT);
});

it('injects context tools into agents by default', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect(MemoryAgent::$tools)->toHaveCount(1)
        ->and(collect(MemoryAgent::$tools[0])->map(fn (object $tool): string => class_basename($tool))->all())
        ->toBe(['GetMessages', 'ListParticipants', 'GetUser', 'GetCurrentUser', 'GetChannelInfo']);
});

it('does not inject context tools when context is disabled', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram')->withContext(false);

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect(MemoryAgent::$tools)->toBeEmpty();
});

it('merges context tools with the agent tools without duplicates', function (): void {
    $agent = new class extends MemoryAgent implements HasTools
    {
        public function tools(): iterable
        {
            return [new GetMessages(app(AgentContext::class))];
        }
    };

    Converse::agent('support', fn (): MemoryAgent => $agent)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    $injected = collect(MemoryAgent::$tools[0])->map(fn (object $tool): string => class_basename($tool));
    $merged = collect($agent->tools())->map(fn (object $tool): string => class_basename($tool))->merge($injected);

    expect($injected->all())->toBe(['ListParticipants', 'GetUser', 'GetCurrentUser', 'GetChannelInfo'])
        ->and($merged->all())->toBe(['GetMessages', 'ListParticipants', 'GetUser', 'GetCurrentUser', 'GetChannelInfo']);
});

it('replays a remembered delivery instead of running the agent twice', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', new Message($threadId, 'hello', new Author('U1'), new DateTimeImmutable, isDirectMessage: true, id: 'M1'));

    MessageModel::query()->where('role', 'user')->update(['status' => MessageStatus::Pending]);

    new ProcessPendingMessages('support', $threadId)->handle(app(ConcurrencyManager::class));

    expect(MemoryAgent::$prompts)->toHaveCount(1)
        ->and(MemoryAgent::$prompts[0])->toContain("<content>\nhello\n</content>")
        ->and(MemoryAgent::$started)->toBe(1)
        ->and($this->converse->sent)->toHaveCount(2)
        ->and($this->converse->sent[1]['content'])->toBe('Remembered')
        ->and(app(ConversationStore::class)->meta($threadId, 'support'))->not->toHaveKey('agent_delivery')
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});
