<?php

declare(strict_types=1);

use Illuminate\Http\Request as HttpRequest;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\CreateReaction;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Ai\Tools\GetAttachment;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\Ai\Tools\UpdateMessage;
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

    $context->for($thread, function () use ($tool, $arguments, $expected): void {
        expect(new $tool()->handle(new Request($arguments)))->toBe($expected);
    });
})->with([
    [DeleteMessage::class, ['message_id' => 'M1'], 'The active platform does not support deleting messages.'],
    [UpdateMessage::class, ['message_id' => 'M1', 'text' => 'Updated'], 'The active platform does not support editing messages.'],
    [CreateReaction::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The active platform does not support reactions.'],
    [DeleteReaction::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The active platform does not support reactions.'],
    [GetUser::class, ['user_id' => 'U1'], 'The active platform does not support looking up user profiles.'],
    [GetAttachment::class, ['attachment_id' => 'F1'], 'The active platform does not support attachments.'],
    [CreateEphemeralMessage::class, ['text' => 'Only for you'], 'The [bare] platform does not support ephemeral messages.'],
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
