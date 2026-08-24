<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');
    config()->set('converse.processing.debounce', 0);

    Http::fake(fn ($request) => property_exists($this, 'slackResponder') && $this->slackResponder !== null
        ? ($this->slackResponder)($request)
        : Http::response(['ok' => true, 'ts' => '1700000000.000500']));

    MemoryAgent::$continued = [];
    MemoryAgent::$prompts = [];

    Converse::agent('support', ApprovalAgent::class)->connection('slack');
});

/**
 * @return array<string, mixed>
 */
function slackAction(string $actionId, string $token, string $author = 'U123'): array
{
    return ['payload' => (string) json_encode([
        'type' => 'block_actions',
        'user' => ['id' => $author],
        'channel' => ['id' => 'C123'],
        'message' => ['ts' => '1700000000.000500', 'thread_ts' => '1700000000.000100'],
        'actions' => [['type' => 'button', 'action_id' => $actionId, 'value' => $token, 'action_ts' => '1700000001.000000']],
    ])];
}

function slackRequests(string $method): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $exchange) => $exchange[0])
        ->filter(fn ($request): bool => str_contains($request->url(), $method))
        ->values();
}

function slackApprovalCardToken(): string
{
    $blocks = (array) slackRequests('chat.postMessage')
        ->first(fn ($request): bool => isset($request['blocks']))['blocks'];

    return (string) collect($blocks)->firstWhere('type', 'actions')['elements'][0]['value'];
}

function slackApprovalRequest(): string
{
    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    Converse::incoming('support', $mention);

    return slackApprovalCardToken();
}

it('carries a tool approval through Slack', function (): void {
    $token = slackApprovalRequest();

    [$approval] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-approve-tools', $token),
    ));

    expect($approval->threadId->encode())->toBe('slack:C123:1700000000.000100');

    Converse::incoming('support', $approval);

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['text'] ?? null) === 'Deployment deleted.'))->toBeTrue()
        ->and(slackRequests('chat.update')->contains(fn ($request): bool => str_contains((string) json_encode($request->data()), 'Approved tool request')))->toBeTrue();
});

it('rejects a tool through Slack without running it', function (): void {
    $token = slackApprovalRequest();

    [$rejection] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-reject-tools', $token),
    ));

    Converse::incoming('support', $rejection);

    expect(slackRequests('chat.update')->contains(fn ($request): bool => str_contains((string) json_encode($request->data()), 'Rejected tool request')))->toBeTrue();
});

it('refuses a Slack approval carrying an unknown token', function (): void {
    slackApprovalRequest();

    [$approval] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-approve-tools', 'not-the-token'),
    ));

    Converse::incoming('support', $approval);

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['text'] ?? null) === 'Deployment deleted.'))->toBeFalse()
        ->and(slackRequests('chat.postEphemeral')->contains(fn ($request): bool => str_contains((string) ($request['text'] ?? ''), 'invalid or has expired')))->toBeTrue();
});

it('refuses a Slack approval resumed by another author', function (): void {
    $token = slackApprovalRequest();

    [$approval] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-approve-tools', $token, author: 'U999'),
    ));

    Converse::incoming('support', $approval);

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['text'] ?? null) === 'Deployment deleted.'))->toBeFalse();
});

it('bootstraps a remembered agent from Slack thread history once', function (): void {
    config()->set('converse.agent.history_limit', 2);

    $this->slackResponder = function ($request) {
        if (str_contains($request->url(), 'conversations.replies')) {
            return Http::response(['ok' => true, 'messages' => [
                ['ts' => '1699999999.000000', 'user' => 'U999', 'text' => 'This is outside the context limit.'],
                ['ts' => '1700000000.000000', 'user' => 'U456', 'username' => 'Taylor', 'text' => 'The deployment failed.'],
                ['ts' => '1700000000.000050', 'bot_id' => 'BSELF', 'text' => 'Which environment?'],
                ['ts' => '1700000000.000100', 'user' => 'U123', 'text' => '<@UBOT> production'],
            ]]);
        }

        if (str_contains($request->url(), 'auth.test')) {
            return Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']);
        }

        return Http::response(['ok' => true, 'ts' => '1700000000.000500']);
    };

    Converse::agent('history', MemoryAgent::class)->connection('slack');

    $payload = payload('slack/app_mention');
    $payload['event']['thread_ts'] = '1700000000.000000';
    $payload['event']['text'] = '<@UBOT> production';
    [$mention] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('history', $mention);

    $payload['event_id'] = 'Ev0002';
    $payload['event']['ts'] = '1700000000.000200';
    $payload['event']['event_ts'] = '1700000000.000200';
    $payload['event']['text'] = '<@UBOT> it is still failing';
    [$followUp] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('history', $followUp);

    expect(slackRequests('conversations.replies'))->toHaveCount(1)
        ->and(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain('The deployment failed.')
        ->and(MemoryAgent::$prompts[0])->toContain('"role":"assistant","content":"Which environment?"')
        ->and(MemoryAgent::$prompts[0])->not->toContain('This is outside the context limit.')
        ->and(substr_count(MemoryAgent::$prompts[0], '<@UBOT> production'))->toBe(1)
        ->and(MemoryAgent::$prompts[1])->toBe('<@UBOT> it is still failing')
        ->and(MemoryAgent::$continued)->toBe(['conversation-one']);
});

it('retries a failed reply delivery without replaying the AI turn', function (): void {
    $failed = false;

    $this->slackResponder = function ($request) use (&$failed) {
        if (str_contains($request->url(), 'conversations.replies')) {
            return Http::response(['ok' => true, 'messages' => []]);
        }

        if (str_contains($request->url(), 'chat.postMessage') && ! $failed) {
            $failed = true;

            throw new RuntimeException('Slack send failed.');
        }

        return Http::response(['ok' => true]);
    };

    Converse::agent('failing-send', MemoryAgent::class)->connection('slack');

    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    expect(fn () => Converse::incoming('failing-send', $mention))->toThrow(RuntimeException::class, 'Slack send failed.')
        ->and(app(ConversationStore::class)->agentConversation('failing-send', $mention->threadId))->toBe('conversation-one');

    $owner = app(ThreadCoordinator::class)->concurrencyState('failing-send', $mention->threadId)['owner'];
    app(ConcurrencyManager::class)->release('failing-send', $mention->threadId, $owner);

    Converse::incoming('failing-send', $mention);

    expect(MemoryAgent::$prompts)->toHaveCount(1)
        ->and(slackRequests('chat.postMessage')->filter(fn ($request): bool => ($request['text'] ?? null) === 'Remembered'))->toHaveCount(1);
});

it('does not bootstrap messages that arrive while Slack history is loading', function (): void {
    $threadId = new ThreadId('slack', 'C123', '1700000000.000000');
    $later = new Message($threadId, '<@UBOT> later message', new Author('U789'), isMention: true, id: '1700000000.000200');
    $injected = false;

    $this->slackResponder = function ($request) use (&$injected, $later) {
        if (str_contains($request->url(), 'conversations.replies')) {
            if (! $injected) {
                $injected = true;
                Converse::incoming('history-race', $later);
            }

            return Http::response(['ok' => true, 'messages' => [
                ['ts' => '1700000000.000000', 'user' => 'U456', 'text' => 'Earlier context'],
                ['ts' => '1700000000.000100', 'user' => 'U123', 'text' => '<@UBOT> current message'],
                ['ts' => '1700000000.000200', 'user' => 'U789', 'text' => '<@UBOT> later message'],
            ]]);
        }

        return Http::response(['ok' => true, 'ts' => '1700000000.000500']);
    };

    Converse::agent('history-race', MemoryAgent::class)->connection('slack');

    $payload = payload('slack/app_mention');
    $payload['event']['thread_ts'] = $threadId->thread;
    $payload['event']['text'] = '<@UBOT> current message';
    [$mention] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('history-race', $mention);

    expect(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain('Earlier context')
        ->and(MemoryAgent::$prompts[0])->not->toContain('<@UBOT> later message')
        ->and(MemoryAgent::$prompts[1])->toBe('<@UBOT> later message')
        ->and(slackRequests('conversations.replies'))->toHaveCount(1);
});
