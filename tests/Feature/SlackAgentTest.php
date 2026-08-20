<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');
    config()->set('converse.processing.debounce', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700000000.000500'])]);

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
