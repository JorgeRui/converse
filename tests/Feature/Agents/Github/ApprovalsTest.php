<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;

beforeEach(function (): void {
    config()->set('converse.connections.github.app_id', '12345');
    config()->set('converse.connections.github.private_key', githubPrivateKey());

    githubFake(['api.github.com/*' => Http::response(['id' => 6001])]);

    MemoryAgent::$continued = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];

    Converse::agent('support', ApprovalAgent::class)->connection('github');
});

function githubComment(string $body, int $id = 5001, string $login = 'janedoe', string $bot = 'support'): void
{
    $payload = payload('github/issue_comment');
    $payload['comment'] = [...$payload['comment'], 'id' => $id, 'body' => $body, 'user' => ['login' => $login, 'type' => 'User']];

    foreach (Converse::connection('github')->events($payload) as $event) {
        Converse::incoming($bot, $event);
    }
}

function githubBodies(string $method): Collection
{
    return githubRequests()
        ->filter(fn ($request): bool => $request->method() === $method)
        ->map(fn ($request): string => (string) ($request['body'] ?? ''))
        ->values();
}

it('carries a tool approval through a GitHub reply', function (): void {
    githubComment('@converse delete the deployment');

    expect(githubBodies('POST')->first())->toContain('Reply `approve` or `reject` to answer.');

    githubComment('approve', 5002);

    expect(githubBodies('POST'))->toContain('Deployment deleted.')
        ->and(githubBodies('PATCH')->contains(fn (string $body): bool => str_contains($body, 'Approved tool request')))->toBeTrue();
});

it('routes an approval reply from someone other than the requester as a normal comment', function (): void {
    githubComment('@converse delete the deployment');

    githubComment('yes', 5002, 'someone-else');

    expect(githubBodies('POST'))->toHaveCount(2)
        ->not->toContain('This approval request is invalid or has expired.')
        ->and(githubBodies('POST')->last())->toContain('Reply `approve` or `reject` to answer.')
        ->and(githubBodies('PATCH'))->toBeEmpty();
});

it('reads an approval reply that mentions the bot', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('github')->unsubscribeFromMentions();

    githubComment('@converse delete the deployment');

    githubComment('@converse approve', 5002);

    expect(githubBodies('POST'))->toContain('Deployment deleted.');
});

it('posts the approval notice publicly because GitHub has no ephemeral messages', function (): void {
    $remembering = true;

    Converse::agent('forgetful', function () use (&$remembering): Agent {
        return $remembering ? new ApprovalAgent : new SupportAgent;
    })->connection('github');

    githubComment('@converse delete the deployment', bot: 'forgetful');

    $remembering = false;

    githubComment('approve', 5002, bot: 'forgetful');

    expect(githubBodies('POST')->last())->toBe('This agent cannot resume approval requests.');
});
