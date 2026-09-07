<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Drivers\Github\GithubDriver;

function signedGithubRequest(string $content, string $secret = 'shh'): Request
{
    $request = Request::create('/converse/demo/github', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

    $request->headers->set('X-Hub-Signature-256', 'sha256='.hash_hmac('sha256', $content, $secret));

    return $request;
}

it('verifies the GitHub webhook signature with a timing-safe comparison', function (): void {
    $driver = new GithubDriver(['name' => 'github', 'driver' => 'github', 'webhook_secret' => 'shh']);

    expect($driver->verify(signedGithubRequest('{"zen":"Keep it logically awesome."}')))->toBeTrue()
        ->and($driver->verify(signedGithubRequest('{"zen":"Keep it logically awesome."}', 'nope')))->toBeFalse()
        ->and($driver->verify(Request::create('/converse/demo/github', 'POST')))->toBeFalse();
});

it('rejects GitHub webhooks when no secret is configured', function (): void {
    $driver = new GithubDriver(['name' => 'github', 'driver' => 'github']);

    expect($driver->verify(signedGithubRequest('{}', '')))->toBeFalse();
});
