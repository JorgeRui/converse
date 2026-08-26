<?php

declare(strict_types=1);

use Illuminate\Http\Request as HttpRequest;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\ReactToMessage;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

it('reports unsupported platform capabilities instead of throwing', function (string $tool, array $arguments, string $expected): void {
    $context = app(AgentContext::class);
    $thread = new Thread(new ThreadId('bare', 'C1', 'T1'), new BareToolDriver(['name' => 'bare']), app(ConversationStore::class));

    $context->for($thread, function () use ($context, $tool, $arguments, $expected): void {
        expect(new $tool($context)->handle(new Request($arguments)))->toBe($expected);
    });
})->with([
    [DeleteMessage::class, ['message_id' => 'M1'], 'The active platform does not support deleting messages.'],
    [EditMessage::class, ['message_id' => 'M1', 'text' => 'Updated'], 'The active platform does not support editing messages.'],
    [ReactToMessage::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The active platform does not support reactions.'],
    [RemoveReaction::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The active platform does not support reactions.'],
]);

class BareToolDriver extends Driver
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
