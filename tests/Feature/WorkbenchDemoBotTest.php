<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\McpTool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\RoutingSlot;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Mcp\Client\Primitives\Tool;
use Workbench\App\Ai\KnowledgeAgent;
use Workbench\App\Bots\KnowledgeBot;

beforeEach(function (): void {
    Cache::flush();

    Http::fake(['boost.laravel.com/*' => function (Request $request) {
        $payload = json_decode($request->body(), true);
        $id = $payload['id'] ?? null;

        if ($id === null) {
            return Http::response('', 202);
        }

        return Http::response(['jsonrpc' => '2.0', 'id' => $id, 'result' => match ($payload['method'] ?? '') {
            'initialize' => [
                'protocolVersion' => $payload['params']['protocolVersion'],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'Boost Hosted Server', 'version' => '0.0.1'],
            ],
            'tools/list' => ['tools' => [[
                'name' => KnowledgeAgent::DOCS_TOOL,
                'description' => 'Search Laravel ecosystem documentation.',
                'inputSchema' => ['type' => 'object', 'properties' => ['queries' => ['type' => 'array']], 'required' => ['queries']],
            ]]],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'Laravel queues allow you to defer work.']]],
            default => [],
        }]);
    }]);

    require __DIR__.'/../../workbench/routes/bot.php';

    $this->fake = Converse::fake();
    $this->threadId = new ThreadId('slack', 'C123', '1700.1');
    $this->author = new Author('U1', 'Jane Doe', 'janedoe');
});

$commands = [
    'help', 'ping', 'docs', 'card', 'raw', 'markdown', 'lifecycle', 'emoji', 'meta',
    'subscribe', 'unsubscribe', 'typing', 'whoami', 'channel', 'history',
    'attach', 'ephemeral', 'dm', 'stream', 'event', 'nonsense',
];

it('handles every demo command', function (string $name): void {
    Converse::incoming('knowledge', new Command($this->threadId, $name, $this->author));

    $name === 'stream'
        ? $this->fake->assertStreamed(fn (string $content): bool => str_contains($content, 'in place.'))
        : $this->fake->assertSent();
})->with($commands);

it('searches the documentation over MCP', function (): void {
    Converse::incoming('knowledge', new Command($this->threadId, 'docs', $this->author, 'queue retries'));

    $this->fake->assertSent(fn (Markdown $content): bool => str_contains((string) $content, 'Laravel queues allow you to defer work.'));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'boost.laravel.com/mcp')
        && ($body = json_decode($request->body(), true))['method'] === 'tools/call'
        && $body['params']['name'] === KnowledgeAgent::DOCS_TOOL
        && $body['params']['arguments']['queries'] === ['queue retries']);
});

it('explains how to search when no query is given', function (): void {
    Converse::incoming('knowledge', new Command($this->threadId, 'docs', $this->author));

    $this->fake->assertSent(fn (string $content): bool => str_contains($content, '/docs queue retries'));

    Http::assertNothingSent();
});

it('caches the discovered MCP tool list for an hour', function (): void {
    $agent = new KnowledgeAgent;

    expect(collect($agent->tools())->pluck('name'))->toContain(KnowledgeAgent::DOCS_TOOL);

    $listCalls = fn (): int => collect(Http::recorded())
        ->filter(fn (array $pair): bool => (json_decode($pair[0]->body(), true)['method'] ?? '') === 'tools/list')
        ->count();

    expect($listCalls())->toBe(1);

    $agent->tools();

    expect($listCalls())->toBe(1)
        ->and(Cache::get(KnowledgeAgent::CACHE_KEY))->toHaveCount(1);
});

it('rebuilds cached MCP tools against a live client', function (): void {
    new KnowledgeAgent()->tools();

    $tool = collect(new KnowledgeAgent()->tools())
        ->first(fn (object $tool): bool => $tool instanceof Tool && $tool->name === KnowledgeAgent::DOCS_TOOL);

    expect(new McpTool($tool)->handle(new ToolRequest(['queries' => ['queues']])))
        ->toContain('Laravel queues allow you to defer work.');
});

it('handles card button actions', function (string $actionId): void {
    Converse::incoming('knowledge', new Action($this->threadId, $actionId, $this->author, '1042', '99'));

    $this->fake->assertSent(fn (string $content): bool => $content !== '');
})->with(['demo-approve', 'demo-deny', 'unknown-action']);

it('handles reactions across platform emoji formats', function (): void {
    Converse::incoming('knowledge', new Reaction($this->threadId, Emoji::ThumbsUp->value, $this->author, '99'));

    $this->fake->assertSent(fn (string $content): bool => str_contains($content, 'thumbs up'));
});

it('subscribes the thread on a mention', function (): void {
    $message = new Message($this->threadId, 'hey there', $this->author, new DateTimeImmutable, isMention: true);

    Converse::incoming('knowledge', $message);

    expect(Converse::threadFor($this->threadId, bot: 'knowledge')->isSubscribed())->toBeTrue();
    $this->fake->assertSent(fn (string $content): bool => str_contains($content, 'now subscribed'));
});

it('reports queued messages batched into one turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);
    Converse::bot('knowledge')->thread('slack', 'C123', '1700.1')->subscribe();

    Converse::incoming('knowledge', new Message($this->threadId, 'first', $this->author, new DateTimeImmutable));
    Converse::incoming('knowledge', new Message($this->threadId, 'second', $this->author, new DateTimeImmutable));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);
    app(ConcurrencyManager::class)->processPending('knowledge', $this->threadId, 0);
    app(ConcurrencyManager::class)->processPending('knowledge', $this->threadId, 1);

    $this->fake->assertSent(fn (string $content): bool => str_contains($content, 'Queued 2 messages')
        && str_contains($content, 'first | second'));
});

it('answers direct messages', function (): void {
    Converse::incoming('knowledge', new Message($this->threadId, 'hello', $this->author, new DateTimeImmutable, isDirectMessage: true));

    $this->fake->assertSent(fn (string $content): bool => str_contains($content, 'direct message handler'));
});

it('only answers unsubscribed messages that match', function (): void {
    Converse::incoming('knowledge', new Message($this->threadId, 'unrelated chatter', $this->author, new DateTimeImmutable));

    $this->fake->assertNothingSent();

    Converse::incoming('knowledge', new Message($this->threadId, 'converse help', $this->author, new DateTimeImmutable));

    $this->fake->assertSent(fn (string $content): bool => str_contains($content, 'Send /help'));
});

it('loads the demo composition from the workbench routes', function (): void {
    $bot = Converse::bot('knowledge');

    expect($bot->registered)->toBe([KnowledgeBot::class])
        ->and($bot->connectionNames())->toBe(['slack', 'telegram', 'whatsapp'])
        ->and($bot->handlerFor(RoutingSlot::Fallback))->toBe([KnowledgeBot::class, 'handleFallback']);
});
