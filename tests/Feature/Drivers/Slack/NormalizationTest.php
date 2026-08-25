<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('normalizes an app_mention into a mention message threaded on the mention', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/app_mention')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue()
        ->and($event->threadId->channel)->toBe('C123')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('1700000000.000100')
        ->and($event->eventId)->toBe('Ev0001')
        ->and($event->sentAt?->getTimestamp())->toBe(1700000000);
});

it('distinguishes the current Slack bot from other bots', function (): void {
    Http::fake(['slack.com/api/auth.test' => Http::response(['ok' => true, 'bot_id' => 'BSELF'])]);
    $payload = payload('slack/channel_message');
    unset($payload['event']['user']);
    $payload['event']['subtype'] = 'bot_message';
    $payload['event']['bot_id'] = 'BOTHER';

    [$external] = iterator_to_array($this->driver->events($payload));

    $payload['event']['bot_id'] = 'BSELF';
    [$self] = iterator_to_array($this->driver->events($payload));

    expect($external->author->isBot)->toBeTrue()
        ->and($external->author->isCurrentBot)->toBeFalse()
        ->and($self->author->isCurrentBot)->toBeTrue();

    Http::assertSentCount(1);
});

it('normalizes an im message into a direct message', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/direct_message')));

    expect($event->isDirectMessage)->toBeTrue()
        ->and($event->isMention)->toBeFalse();
});

it('normalizes channel message mentions when app_mention is not subscribed', function (): void {
    $payload = payload('slack/channel_message');

    $payload['event']['text'] = '<@UBOT> deploy api';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention)->toBeTrue();
});

it('normalizes plain channel messages for subscribed and pattern routing', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/channel_message')));

    expect($event->text)->toBe('deploy api to production')
        ->and($event->isMention)->toBeFalse()
        ->and($event->threadId->thread)->toBe('1700000000.000100');
});

it('normalizes block_actions interactivity payloads into actions', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->messageId)->toBe('1700000000.000400')
        ->and($event->id)->toBe('1700000001.000000')
        ->and($event->author->id)->toBe('U123');
});

it('resolves interactivity from the container when the payload has no message', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions_container'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('deploy-strategy')
        ->and($event->value)->toBe('canary')
        ->and($event->messageId)->toBe('1700000000.000600')
        ->and($event->threadId->channel)->toBe('C777')
        ->and($event->threadId->thread)->toBe('1700000000.000500')
        ->and($event->author->username)->toBe('casey');
});

it('ignores Slack system message subtypes', function (): void {
    $subtypes = ['channel_join', 'channel_topic', 'group_leave', 'message_replied', 'tombstone'];

    foreach ($subtypes as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;
        $payload['event']['text'] = '<@U123> has joined the channel';

        expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
    }
});

it('keeps content carrying message subtypes', function (): void {
    foreach (['file_share', 'thread_broadcast', 'me_message', 'bot_message'] as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;

        expect(iterator_to_array($this->driver->events($payload)))->toHaveCount(1);
    }
});

it('normalizes the Chat SDK Slack message update fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_changed')));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message->text)->toBe('deploy web to production')
        ->and($event->message->id)->toBe('1700000000.000300')
        ->and($event->message->eventId)->toBe('Ev0004')
        ->and($event->message->editedAt?->getTimestamp())->toBe(1700000060)
        ->and($event->previous?->text)->toBe('deploy api to production')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('Ev0004');
});

it('normalizes the Chat SDK Slack message deletion fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_deleted')));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId)->toBe('1700000000.000300')
        ->and($event->previous?->text)->toBe('deploy web to production')
        ->and($event->deletedAt?->getTimestamp())->toBe(1700000070)
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('Ev0005');
});

it('ignores malformed Slack message lifecycle events', function (string $fixture, array $forget): void {
    $payload = payload($fixture);

    foreach ($forget as $key) {
        data_forget($payload, $key);
    }

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
})->with([
    'updated message without content' => ['slack/message_changed', ['event.message']],
    'updated message without identity' => ['slack/message_changed', ['event.message.ts']],
    'deleted message without identity' => ['slack/message_deleted', ['event.deleted_ts', 'event.previous_message.ts']],
    'lifecycle event without channel' => ['slack/message_deleted', ['event.channel']],
]);

it('normalizes slash commands', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/slash_command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production')
        ->and($event->id)->toBe('13345224609.738474920.8088930838d88f008e1');
});

it('normalizes reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji)->toBe('thumbsup')
        ->and($event->messageId)->toBe('1700000000.000100')
        ->and($event->threadId->channel)->toBe('C123')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->added)->toBeTrue();
});

it('leaves a reaction at the channel root when the item carries no timestamp', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event->threadId->thread)->toBeNull()
        ->and($event->messageId)->toBeNull();
});

it('normalizes removed reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_removed',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji)->toBe('thumbsup')
        ->and($event->added)->toBeFalse();
});
