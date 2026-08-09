<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\AttachmentType;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Drivers\Slack\ModalRenderer;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\Modals\ExternalSelect;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\ModalResponse;
use Laravel\Converse\Modals\OptionGroup;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

beforeEach(function () {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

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

it('verifies v0 signatures and rejects stale timestamps', function () {
    $content = (string) json_encode(payload('slack/app_mention'));

    expect($this->driver->verify(signedSlackRequest($content)))->toBeTrue()
        ->and($this->driver->verify(signedSlackRequest($content, 'wrong-secret')))->toBeFalse()
        ->and($this->driver->verify(signedSlackRequest($content, timestamp: time() - 301)))->toBeFalse();
});

it('rejects requests missing their signature headers', function () {
    $content = (string) json_encode(payload('slack/app_mention'));

    $unsigned = Request::create('/converse/demo', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

    $withoutSignature = signedSlackRequest($content);
    $withoutSignature->headers->remove('X-Slack-Signature');

    $withoutTimestamp = signedSlackRequest($content);
    $withoutTimestamp->headers->remove('X-Slack-Request-Timestamp');

    expect($this->driver->verify($unsigned))->toBeFalse()
        ->and($this->driver->verify($withoutSignature))->toBeFalse()
        ->and($this->driver->verify($withoutTimestamp))->toBeFalse();
});

it('answers the url_verification challenge inline', function () {
    $request = Request::create('/converse/demo', 'POST', [
        'type' => 'url_verification',
        'challenge' => 'ch4113ng3',
    ]);

    expect($this->driver->respond($request)?->getContent())->toBe('{"challenge":"ch4113ng3"}');
});

it('normalizes an app_mention into a mention message threaded on the mention', function () {
    [$event] = iterator_to_array($this->driver->events(payload('slack/app_mention')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue()
        ->and($event->threadId->channel)->toBe('C123')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('C123:1700000000.000100');
});

it('normalizes an im message into a direct message', function () {
    [$event] = iterator_to_array($this->driver->events(payload('slack/direct_message')));

    expect($event->isDirectMessage)->toBeTrue()
        ->and($event->isMention)->toBeFalse();
});

it('normalizes channel message mentions when app_mention is not subscribed', function () {
    $payload = payload('slack/channel_message');

    $payload['event']['text'] = '<@UBOT> deploy api';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention)->toBeTrue();
});

it('normalizes plain channel messages for subscribed and pattern routing', function () {
    [$event] = iterator_to_array($this->driver->events(payload('slack/channel_message')));

    expect($event->text)->toBe('deploy api to production')
        ->and($event->isMention)->toBeFalse()
        ->and($event->threadId->thread)->toBe('1700000000.000100');
});

it('normalizes block_actions interactivity payloads into actions', function () {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->messageId)->toBe('1700000000.000400')
        ->and($event->author->id)->toBe('U123');
});

it('normalizes slash commands', function () {
    [$event] = iterator_to_array($this->driver->events(payload('slack/slash_command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production');
});

it('opens action-triggered Slack modals with preserved thread metadata', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'view' => ['id' => 'V123']])]);
    $request = Request::create('/converse/demo', 'POST', [
        'payload' => json_encode(payload('slack/block_actions')),
    ]);
    $modal = Modal::make('feedback', 'Feedback')
        ->metadata('ticket-42')
        ->inputs(TextInput::make('comment', 'Comment'));

    $trigger = $this->driver->modalTrigger($request);
    $response = $this->driver->openModal($trigger, $modal);

    expect($trigger)->toBeInstanceOf(Action::class)
        ->and($response->getStatusCode())->toBe(200);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/views.open')
        && $request['trigger_id'] === '13345224609.738474920.8088930838d88f008e0'
        && $request['view']['callback_id'] === 'feedback'
        && json_decode($request['view']['private_metadata'], true)['thread_id'] === 'slack:QzEyMw:MTcwMDAwMDAwMC4wMDAxMDA'
        && json_decode($request['view']['private_metadata'], true)['message_id'] === '1700000000.000400');
});

it('resolves the message that opened a Slack modal from the submission', function () {
    Http::fake([
        'slack.com/*' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700000000.000400', 'text' => 'Original', 'user' => 'U123'],
        ]]),
    ]);

    $payload = payload('slack/view_submission');
    $payload['view']['private_metadata'] = json_encode([
        'thread_id' => (new ThreadId('slack', 'C123', '1700000000.000100'))->encode(),
        'metadata' => 'ticket-42',
        'message_id' => '1700000000.000400',
    ], JSON_THROW_ON_ERROR);

    [$submission] = iterator_to_array($this->driver->events(['payload' => json_encode($payload)]));

    expect($submission->messageId)->toBe('1700000000.000400')
        ->and($submission->relatedMessage()->text)->toBe('Original');
});

it('normalizes Slack modal submissions and closes', function () {
    [$submission] = iterator_to_array($this->driver->events([
        'payload' => json_encode(payload('slack/view_submission')),
    ]));
    [$closed] = iterator_to_array($this->driver->events([
        'payload' => json_encode(payload('slack/view_closed')),
    ]));

    expect($submission)->toBeInstanceOf(ModalSubmission::class)
        ->and($submission->modalId)->toBe('feedback')
        ->and($submission->threadId->thread)->toBe('1700000000.000100')
        ->and($submission->metadata)->toBe('ticket-42')
        ->and($submission->values)->toBe(['comment' => 'Needs more detail', 'priority' => 'high'])
        ->and($submission->id)->toStartWith('modal:')
        ->and($closed)->toBeInstanceOf(ModalClosed::class)
        ->and($closed->cleared)->toBeTrue()
        ->and($closed->id)->toStartWith('modal:');
});

it('returns Slack modal validation errors inline', function () {
    $request = Request::create('/converse/demo', 'POST', [
        'payload' => json_encode(payload('slack/view_submission')),
    ]);
    $submission = $this->driver->modalEvent($request);
    $response = $this->driver->respondToModal(
        $submission,
        ModalResponse::errors(['comment' => 'Please provide more detail.']),
    );

    expect($response->getContent())->toBe('{"response_action":"errors","errors":{"comment":"Please provide more detail."}}');
});

it('normalizes Slack external option requests and renders grouped options', function () {
    $request = Request::create('/converse/demo', 'POST', [
        'payload' => json_encode(payload('slack/block_suggestion')),
    ]);
    $event = $this->driver->optionsLoad($request);
    $response = $this->driver->respondToOptions([
        OptionGroup::make('People')->options(SelectOption::make('U123', 'Alice')),
    ]);

    expect($event?->inputId)->toBe('assignee')
        ->and($event?->query)->toBe('ali')
        ->and($event?->modalId)->toBe('feedback')
        ->and($event?->metadata)->toBe('ticket-42')
        ->and($response->getContent())->toContain('option_groups', 'Alice', 'U123');
});

it('ignores non-modal and malformed Slack option requests', function () {
    $message = payload('slack/block_suggestion');
    unset($message['view']);
    $malformed = payload('slack/block_suggestion');
    $malformed['view']['private_metadata'] = 'invalid';

    expect($this->driver->optionsLoad(Request::create('/converse/demo', 'POST', [
        'payload' => json_encode($message),
    ])))->toBeNull()
        ->and($this->driver->optionsLoad(Request::create('/converse/demo', 'POST', [
            'payload' => json_encode($malformed),
        ])))->toBeNull();
});

it('preserves zero-valued Slack external options', function () {
    $response = $this->driver->respondToOptions([SelectOption::make('0', 'Nobody')]);

    expect($response->getContent())->toBe('{"options":[{"text":{"type":"plain_text","text":"Nobody"},"value":"0"}]}');
});

it('renders Slack external selects in modal forms', function () {
    $view = ModalRenderer::render(
        Modal::make('assign', 'Assign')->inputs(
            ExternalSelect::make('assignee', 'Assignee')->minQueryLength(1),
        ),
        new ThreadId('slack', 'C123'),
    );

    expect($view['blocks'][0]['element'])->toMatchArray([
        'type' => 'external_select',
        'action_id' => 'assignee',
        'min_query_length' => 1,
    ]);
});

it('normalizes reactions', function () {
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
        ->and($event->added)->toBeTrue();
});

it('normalizes removed reactions', function () {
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

it('posts messages into the thread', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $sent = $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), 'Hello');

    expect($sent->id)->toBe('1700.1');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage')
        && $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['text'] === 'Hello');
});

it('opens a direct message thread', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']])]);

    $thread = Converse::sendDirectMessage('slack', new Author('U123'));

    expect($thread->threadId->channel)->toBe('D123')
        ->and($thread->threadId->thread)->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/conversations.open')
        && $request['users'] === 'U123');
});

it('posts cards as Block Kit with a fallback text', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);

    $this->driver->send(
        new ThreadId('slack', 'C123'),
        Card::make('Hi')->actions(Button::make('go')->label('Go')),
    );

    Http::assertSent(fn ($request) => isset($request['blocks']) && $request['text'] === 'Hi');
});

it('does not let raw Slack cards override transport routing', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);
    $card = Card::make('Safe')->raw('slack', [
        'channel' => 'C-OTHER',
        'thread_ts' => 'other-thread',
        'blocks' => [['type' => 'divider']],
    ]);

    $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), $card);

    Http::assertSent(fn ($request) => $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0');

    $this->driver->send(new ThreadId('slack', 'C123'), $card);

    Http::assertSent(fn ($request) => $request['channel'] === 'C123'
        && ! isset($request['thread_ts']));
});

it('reacts with Slack shortcodes', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->react(new SentMessage(new ThreadId('slack', 'C123'), '1700.0'), Emoji::Party);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'reactions.add')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('sets an assistant status while typing in a thread', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->typing(new ThreadId('slack', 'C123', '1700.0'));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['channel_id'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['status'] === 'is thinking...');
});

it('does not set an assistant status without a thread', function () {
    Http::fake();

    $this->driver->typing(new ThreadId('slack', 'C123'));

    Http::assertNothingSent();
});

it('throws when Slack reports an API error', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);

    $this->driver->send(new ThreadId('slack', 'nope'), 'Hello');
})->throws(RuntimeException::class, 'channel_not_found');

it('streams natively via chat.startStream when available', function () {
    config()->set('converse.streaming.interval', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.3'])]);

    $sent = $this->driver->stream(new ThreadId('slack', 'C123'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.3');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.startStream'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.appendStream') && $request['markdown_text'] === 'Hel');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.stopStream'));
});

it('falls back to throttled edits when native streaming is unavailable', function () {
    config()->set('converse.streaming.interval', 0);

    Http::fake([
        'slack.com/api/chat.startStream' => Http::response(['ok' => false, 'error' => 'method_not_supported']),
        'slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.4']),
    ]);

    $sent = $this->driver->stream(new ThreadId('slack', 'C123'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.4');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.update') && $request['text'] === 'Hello');
});

it('fetches thread history from conversations.replies', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'messages' => [
        ['ts' => '1700.0', 'user' => 'U123', 'text' => 'question'],
        ['ts' => '1700.1', 'bot_id' => 'B1', 'text' => 'answer'],
    ]])]);

    $messages = iterator_to_array($this->driver->messages(new ThreadId('slack', 'C123', '1700.0')));

    expect($messages)->toHaveCount(2)
        ->and($messages[1]->author->isBot)->toBeTrue();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'conversations.replies'));
});

it('normalizes uploaded files into attachments', function () {
    $payload = payload('slack/channel_message');
    $payload['event']['files'] = [[
        'id' => 'F1',
        'name' => 'diagram.png',
        'mimetype' => 'image/png',
        'size' => 2048,
        'original_w' => 800,
        'original_h' => 600,
        'url_private' => 'https://files.slack.com/f/F1/diagram.png',
    ]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->attachments)->toHaveCount(1)
        ->and($event->attachments[0]->type)->toBe(AttachmentType::Image)
        ->and($event->attachments[0]->name)->toBe('diagram.png')
        ->and($event->attachments[0]->size)->toBe(2048)
        ->and($event->attachments[0]->height)->toBe(600);
});

it('authorizes private file downloads with the bot token', function () {
    expect($this->driver->attachment('https://files.slack.com/f/F1/diagram.png'))->toBe([
        'url' => 'https://files.slack.com/f/F1/diagram.png',
        'headers' => ['Authorization' => 'Bearer xoxb-test'],
    ]);
});

it('uploads attachments through the external upload flow', function () {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/1', 'file_id' => 'F9']),
        'files.slack.com/upload/*' => Http::response('ok'),
        'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [['id' => 'F9']]]),
    ]);

    $sent = Converse::thread('slack', 'C1')->send('Here is the report.', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    expect($sent->id)->toBe('F9');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'files.completeUploadExternal')
        && $request['initial_comment'] === 'Here is the report.'
        && $request['files'] === '[{"id":"F9","title":"report.pdf"}]');
});
