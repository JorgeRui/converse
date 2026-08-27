<?php

declare(strict_types=1);

use Illuminate\Http\Request as HttpRequest;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplateMessage;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

it('sends an allowed template with its body parameters', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), new Author('user-1', 'Taylor'));

    $context->for($thread, function () use ($context): void {
        expect(new SendTemplateMessage(['order_update'], $context)->handle(new Request([
            'name' => 'order_update',
            'language' => 'en_US',
            'parameters' => ['ABC-1', 'today'],
        ])))->toContain('Template [order_update] sent');
    });

    expect($fake->templates)->toHaveCount(1)
        ->and($fake->templates[0]['components'])->toBe([[
            'type' => 'body',
            'parameters' => [
                ['type' => 'text', 'text' => 'ABC-1'],
                ['type' => 'text', 'text' => 'today'],
            ],
        ]]);
});

it('refuses templates outside the allowed list', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), new Author('user-1', 'Taylor'));

    $context->for($thread, function () use ($context): void {
        expect(new SendTemplateMessage(['order_update'], $context)->handle(new Request([
            'name' => 'invented_template',
            'language' => 'en_US',
        ])))->toBe('That template is not allowed. Allowed templates: order_update.');
    });
});

it('describes an unrestricted template list and sends without parameters', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), new Author('user-1', 'Taylor'));
    $tool = new SendTemplateMessage([], $context);

    $context->for($thread, function () use ($tool): void {
        expect($tool->handle(new Request(['name' => 'order_update', 'language' => 'en_US'])))
            ->toContain('Template [order_update] sent');
    });

    expect($tool->description())->toContain('The template must already be approved on the platform.')
        ->and($fake->templates[0]['components'])->toBeEmpty();
});

it('reports platforms without template support', function (): void {
    $context = app(AgentContext::class);
    $thread = new Thread(new ThreadId('bare', 'C1', 'T1'), new BareTemplateDriver(['name' => 'bare']), app(ConversationStore::class));

    $context->for($thread, function () use ($context): void {
        expect(new SendTemplateMessage([], $context)->handle(new Request(['name' => 'order_update', 'language' => 'en_US'])))
            ->toBe('The [bare] platform does not support message templates.');
    });
});

class BareTemplateDriver extends Driver
{
    public function verify(HttpRequest $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($threadId, 'M1');
    }
}
