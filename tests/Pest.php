<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\TestCase;
use Laravel\Converse\ValueObjects\ThreadId;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function threadId(string $connection = 'slack', string $channel = 'C1', ?string $thread = null): ThreadId
{
    return new ThreadId($connection, $channel, $thread);
}

/**
 * @return array<string, mixed>
 */
function payload(string $name): array
{
    return File::json(__DIR__."/Fixtures/{$name}.json");
}

function signedWhatsAppRequest(array $payload, string $secret = 'app-secret'): Request
{
    $content = (string) json_encode($payload);
    $request = Request::create('/converse/demo/whatsapp', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    $request->headers->set('X-Hub-Signature-256', 'sha256='.hash_hmac('sha256', $content, $secret));

    return $request;
}

function signedSlackRequest(string $content, ?string $secret = 'secret', ?int $timestamp = null): Request
{
    $timestamp ??= time();

    $request = Request::create('/converse/demo', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $content);

    $request->headers->set('X-Slack-Request-Timestamp', (string) $timestamp);
    $request->headers->set('X-Slack-Signature', 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", (string) $secret));

    return $request;
}

/**
 * @return array<string, mixed>
 */
function slackAction(string $actionId, string $token, string $user = 'U123'): array
{
    return ['payload' => (string) json_encode([
        'type' => 'block_actions',
        'user' => ['id' => $user],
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
