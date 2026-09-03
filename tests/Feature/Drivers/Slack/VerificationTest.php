<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('verifies v0 signatures and rejects stale timestamps', function (): void {
    $content = (string) json_encode(payload('slack/app_mention'));

    expect($this->driver->verify(signedSlackRequest($content)))->toBeTrue()
        ->and($this->driver->verify(signedSlackRequest($content, 'wrong-secret')))->toBeFalse()
        ->and($this->driver->verify(signedSlackRequest($content, timestamp: time() - 301)))->toBeFalse();
});

it('rejects requests missing their signature headers', function (): void {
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

it('rejects requests when the webhook secret is not configured', function (): void {
    $driver = new SlackDriver(['name' => 'slack', 'bot_token' => 'xoxb-test']);

    expect($driver->verify(signedSlackRequest('{}', '')))->toBeFalse();
});

it('answers the url_verification challenge inline', function (): void {
    $request = Request::create('/converse/demo', 'POST', [
        'type' => 'url_verification',
        'challenge' => 'ch4113ng3',
    ]);

    expect($this->driver->createInlineResponse($request)?->getContent())->toBe('{"challenge":"ch4113ng3"}');
});

it('ignores a url_verification challenge that only appears in the query string', function (): void {
    $request = Request::create('/converse/demo?type=url_verification&challenge=ch4113ng3', 'POST', [
        'command' => '/status',
        'channel_id' => 'C123',
    ]);

    expect($this->driver->createInlineResponse($request))->toBeNull();
});
