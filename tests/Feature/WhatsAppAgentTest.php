<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('completes approvals without editing WhatsApp messages', function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.phone_number_id', 'PHONE1');
    config()->set('converse.processing.concurrency.debounce', 0);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.sent']]])]);
    Converse::resolveUsersUsing(fn (): User => new User);
    Converse::agent('support', ApprovalAgent::class)->connection('whatsapp');
    $threadId = new ThreadId('whatsapp', '15551234567');

    Converse::incoming('support', new Message(
        $threadId,
        'Delete the deployment',
        new Author('15551234567'),
        isDirectMessage: true,
        id: 'wamid.inbound',
    ));

    $buttonId = null;
    Http::assertSent(function ($request) use (&$buttonId): bool {
        $buttonId = $request['interactive']['action']['buttons'][0]['reply']['id'] ?? null;

        return is_string($buttonId);
    });
    [, $token] = explode('|', (string) $buttonId, 2);

    Converse::incoming('support', new Action(
        $threadId,
        AgentRunner::APPROVE_ACTION,
        new Author('15551234567'),
        value: $token,
        id: 'wamid.approval',
        isDirectMessage: true,
    ));

    Http::assertSentCount(5);
    Http::assertSent(fn ($request): bool => ($request['text']['body'] ?? null) === 'Deployment deleted.');
    Http::assertSent(fn ($request): bool => ($request['text']['body'] ?? null) === '*Approved tool request*');
});
