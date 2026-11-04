<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700000000.000500', 'message_ts' => '1700000000.000600'])]);

    SlackEphemeralBot::$replyFirst = false;

    Converse::bot('support', SlackEphemeralBot::class)->connection('slack');
});

it('posts an ephemeral reply to a fresh thread at the channel level', function (): void {
    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    Converse::incoming('support', $mention);

    $ephemeral = slackRequests('chat.postEphemeral')->sole();

    expect($ephemeral['channel'])->toBe('C123')
        ->and($ephemeral['user'])->toBe('U123')
        ->and($ephemeral->data())->not->toHaveKey('thread_ts');
});

it('posts an ephemeral reply into a thread that already has replies', function (): void {
    $payload = payload('slack/app_mention');
    $payload['event']['thread_ts'] = '1700000000.000000';
    [$mention] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('support', $mention);

    expect(slackRequests('chat.postEphemeral')->sole()['thread_ts'])->toBe('1700000000.000000');
});

it('posts an ephemeral reply into a fresh thread once the bot has replied', function (): void {
    SlackEphemeralBot::$replyFirst = true;
    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    Converse::incoming('support', $mention);

    expect(slackRequests('chat.postEphemeral')->sole()['thread_ts'])->toBe('1700000000.000100');
});

it('posts an ephemeral message to a channel without a thread', function (): void {
    Converse::connection('slack')->sendEphemeralMessage(new Thread('slack', 'C123'), 'Only you can see this.', new User('U123'));

    expect(slackRequests('chat.postEphemeral')->sole()->data())->not->toHaveKey('thread_ts');
});

it('sends an ephemeral reply in a direct message as a regular message', function (): void {
    [$message] = iterator_to_array(Converse::connection('slack')->events(payload('slack/direct_message')));

    Converse::incoming('support', $message);

    $sent = slackRequests('chat.postMessage')->sole();

    expect(slackRequests('chat.postEphemeral'))->toBeEmpty()
        ->and($sent['channel'])->toBe('D123')
        ->and($sent['thread_ts'])->toBe('1700000000.000200')
        ->and($sent['text'])->toBe('Only you can see this.');
});

class SlackEphemeralBot implements HandlesDirectMessages, HandlesMentions
{
    public static bool $replyFirst = false;

    public function handleMention(Message $message): void
    {
        if (static::$replyFirst) {
            $message->thread()->send('On it.');
        }

        $message->thread()->sendEphemeral('Only you can see this.');
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->sendEphemeral('Only you can see this.');
    }
}
