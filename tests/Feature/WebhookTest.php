<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\ModalResponse;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\OptionsLoad;

beforeEach(function () {
    Bus::fake([HandleInboundEvent::class]);
});

it('rejects webhooks for unknown bots', function () {
    $this->postJson('/converse/nope', [])->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks that fail verification', function () {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo', payload('telegram/message'))->assertUnauthorized();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('acknowledges verified webhooks and queues the payload', function () {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'expected',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->bot === 'demo'
            && $job->chatConnection === 'telegram'
            && $job->payload['update_id'] === 100001,
    );
});

it('routes each platform of a multi-driver bot through its own webhook URL', function () {
    Converse::bot('demo')->connection(['slack', 'telegram']);

    $this->postJson('/converse/demo/telegram', payload('telegram/message'))->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->chatConnection === 'telegram',
    );
});

it('routes two connections of the same platform through their own webhook URLs', function () {
    config()->set('converse.connections.telegram-hr', [
        'driver' => 'telegram',
        'token' => 'hr-token',
        'webhook_secret' => 'hr-secret',
    ]);

    Converse::bot('demo')->connection(['telegram', 'telegram-hr']);

    $this->postJson('/converse/demo/telegram-hr', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'hr-secret',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->chatConnection === 'telegram-hr',
    );
});

it('requires multi-connection bots to name their connection in the URL', function () {
    Converse::bot('demo')->connection(['slack', 'discord']);

    $this->postJson('/converse/demo', payload('slack/app_mention'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks for a connection that is not configured', function () {
    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/nope', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks for a connection the bot is not bound to', function () {
    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/slack', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('dispatches the job onto the configured connection and queue', function () {
    config()->set('converse.queue.connection', 'redis');
    config()->set('converse.queue.queue', 'bots');

    $job = new HandleInboundEvent('demo', 'telegram', []);

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('bots');
});

it('opens registered Slack action modals before queueing', function () {
    config()->set('converse.connections.slack.signing_secret', 'secret');
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'view' => ['id' => 'V123']])]);
    Converse::bot('demo')
        ->connection('slack')
        ->openModalOnAction(
            'approve-refund',
            Modal::make('feedback', 'Feedback')->inputs(TextInput::make('comment', 'Comment')),
        );
    $content = http_build_query(['payload' => json_encode(payload('slack/block_actions'))]);
    $timestamp = time();

    $this->call('POST', '/converse/demo', ['payload' => json_encode(payload('slack/block_actions'))], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertOk();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/views.open'));
    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('returns Slack validation errors without queueing invalid submissions', function () {
    config()->set('converse.connections.slack.signing_secret', 'secret');
    Converse::bot('demo')
        ->connection('slack')
        ->validateModal('feedback', fn (ModalSubmission $submission): array => [
            'comment' => 'Please provide more detail.',
        ]);
    $content = http_build_query(['payload' => json_encode(payload('slack/view_submission'))]);
    $timestamp = time();

    $this->call('POST', '/converse/demo', ['payload' => json_encode(payload('slack/view_submission'))], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertOk()->assertJson([
        'response_action' => 'errors',
        'errors' => ['comment' => 'Please provide more detail.'],
    ]);

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('acknowledges and queues valid Slack modal submissions', function () {
    config()->set('converse.connections.slack.signing_secret', 'secret');
    Converse::bot('demo')
        ->connection('slack')
        ->validateModal('feedback', fn (ModalSubmission $submission): array => [])
        ->onModalSubmit('feedback', fn (ModalSubmission $submission): null => null);
    $content = http_build_query(['payload' => json_encode(payload('slack/view_submission'))]);
    $timestamp = time();

    $this->call('POST', '/converse/demo', ['payload' => json_encode(payload('slack/view_submission'))], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertOk()->assertContent('');

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => isset($job->payload['payload']),
    );
});

it('loads Slack external options inline', function () {
    config()->set('converse.connections.slack.signing_secret', 'secret');
    Converse::bot('demo')
        ->connection('slack')
        ->onOptionsLoad('assignee', fn (OptionsLoad $event): array => [
            SelectOption::make('U999', 'Fallback'),
        ])
        ->onOptionsLoad('assignee', fn (OptionsLoad $event): array => [
            SelectOption::make('U123', 'Alice'),
        ], modalId: 'feedback');
    $content = http_build_query(['payload' => json_encode(payload('slack/block_suggestion'))]);
    $timestamp = time();

    $this->call('POST', '/converse/demo', ['payload' => json_encode(payload('slack/block_suggestion'))], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertOk()->assertJson([
        'options' => [[
            'text' => ['type' => 'plain_text', 'text' => 'Alice'],
            'value' => 'U123',
        ]],
    ]);

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('queues Slack submissions that update the current modal', function () {
    config()->set('converse.connections.slack.signing_secret', 'secret');
    Converse::bot('demo')
        ->connection('slack')
        ->validateModal('feedback', fn (): ModalResponse => ModalResponse::update(
            Modal::make('confirmation', 'Confirm')->inputs(TextInput::make('answer', 'Answer')),
        ));
    $content = http_build_query(['payload' => json_encode(payload('slack/view_submission'))]);
    $timestamp = time();

    $this->call('POST', '/converse/demo', ['payload' => json_encode(payload('slack/view_submission'))], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertOk()->assertJsonPath('response_action', 'update');

    Bus::assertDispatched(HandleInboundEvent::class);
});
