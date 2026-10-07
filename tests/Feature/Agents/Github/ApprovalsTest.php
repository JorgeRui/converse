<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;

beforeEach(function (): void {
    config()->set('converse.connections.github.token', 'test-token');
    config()->set('converse.connections.github.bot_username', 'converse-bot');

    Http::fake(['api.github.com/*' => Http::response(['id' => 6001])]);

    MemoryAgent::$continued = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];

    Converse::agent('support', ApprovalAgent::class)->connection('github');
});

function githubComment(string $body, int $id = 5001, string $login = 'janedoe'): void
{
    $payload = payload('github/issue_comment');
    $payload['comment'] = [...$payload['comment'], 'id' => $id, 'body' => $body, 'user' => ['login' => $login, 'type' => 'User']];

    foreach (Converse::connection('github')->events($payload) as $event) {
        Converse::incoming('support', $event);
    }
}

function githubBodies(string $method): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $exchange) => $exchange[0])
        ->filter(fn ($request): bool => $request->method() === $method)
        ->map(fn ($request): string => (string) ($request['body'] ?? ''))
        ->values();
}

it('carries a tool approval through a GitHub reply', function (): void {
    githubComment('@converse-bot delete the deployment');

    expect(githubBodies('POST')->first())->toContain('Reply `approve` or `reject` to answer.');

    githubComment('approve', 5002);

    expect(githubBodies('POST'))->toContain('Deployment deleted.')
        ->and(githubBodies('PATCH')->contains(fn (string $body): bool => str_contains($body, 'Approved tool request')))->toBeTrue();
});

it('refuses an approval reply from someone other than the requester in a public comment', function (): void {
    githubComment('@converse-bot delete the deployment');

    githubComment('yes', 5002, 'someone-else');

    expect(githubBodies('POST'))->toHaveCount(2)
        ->and(githubBodies('POST')->last())->toBe('This approval request is invalid or has expired.')
        ->and(githubBodies('PATCH'))->toBeEmpty();
});

it('reads an approval reply that mentions the bot', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('github')->unsubscribeFromMentions();

    githubComment('@converse-bot delete the deployment');

    githubComment('@converse-bot approve', 5002);

    expect(githubBodies('POST'))->toContain('Deployment deleted.');
});
