<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Http::fake(fn ($request) => property_exists($this, 'slackResponder') && $this->slackResponder !== null
        ? ($this->slackResponder)($request)
        : Http::response(['ok' => true, 'ts' => '1700000000.000500']));

    MemoryAgent::$continued = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];

    Converse::agent('support', ApprovalAgent::class)->connection('slack');
});

it('carries a tool approval through Slack', function (): void {
    $token = slackApprovalRequest();

    [$approval] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-approve-tools', $token),
    ));

    expect($approval->thread()->encode())->toBe('slack:C123:1700000000.000100');

    Converse::incoming('support', $approval);

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['markdown_text'] ?? null) === 'Deployment deleted.'))->toBeTrue()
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

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['markdown_text'] ?? null) === 'Deployment deleted.'))->toBeFalse()
        ->and(slackRequests('chat.postEphemeral')->contains(fn ($request): bool => str_contains((string) ($request['text'] ?? ''), 'invalid or has expired')))->toBeTrue();
});

it('refuses a Slack approval resumed by another user', function (): void {
    $token = slackApprovalRequest();

    [$approval] = iterator_to_array(Converse::connection('slack')->events(
        slackAction('converse-approve-tools', $token, user: 'U999'),
    ));

    Converse::incoming('support', $approval);

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['markdown_text'] ?? null) === 'Deployment deleted.'))->toBeFalse()
        ->and(slackRequests('chat.postEphemeral')->contains(fn ($request): bool => ($request['text'] ?? null) === 'Only the person who asked can answer this approval request.'))->toBeTrue();
});

it('reads a Slack approval reply that mentions the bot', function (): void {
    slackApprovalRequest();

    $payload = payload('slack/app_mention');
    $payload['event_id'] = 'Ev0002';
    $payload['event']['text'] = '<@UBOT> approve';
    $payload['event']['ts'] = '1700000000.000200';
    $payload['event']['thread_ts'] = '1700000000.000100';

    foreach (Converse::connection('slack')->events($payload) as $reply) {
        Converse::incoming('support', $reply);
    }

    expect(slackRequests('chat.postMessage')->contains(fn ($request): bool => ($request['markdown_text'] ?? null) === 'Deployment deleted.'))->toBeTrue();
});
