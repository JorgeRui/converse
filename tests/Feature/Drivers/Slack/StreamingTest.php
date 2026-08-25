<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('streams natively via chat.startStream when available', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.3'])]);

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.3');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.startStream')
        && $request['channel'] === 'D123'
        && $request['thread_ts'] === '1700.0');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.appendStream') && $request['markdown_text'] === 'Hel');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
});

it('skips native streaming where Slack requires recipient context', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.5'])]);

    $this->driver->stream(new ThreadId('slack', 'C123', '1700.0'), ['Hello']);
    $this->driver->stream(new ThreadId('slack', 'D123'), ['Hello']);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.startStream'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
});

it('falls back to throttled edits when native streaming is unavailable', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake([
        'slack.com/api/chat.startStream' => Http::response(['ok' => false, 'error' => 'method_not_supported']),
        'slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.4']),
    ]);

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.4');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update') && $request['text'] === 'Hello');
});

it('falls back before consuming deltas when Slack does not acquire a stream', function (): void {
    config()->set('converse.streaming.interval', 0);
    $consumed = 0;
    $deltas = (function () use (&$consumed): iterable {
        $consumed++;
        yield 'Hello';
    })();

    Http::fake(function ($request) use (&$consumed) {
        if (str_ends_with($request->url(), '/chat.startStream')) {
            expect($consumed)->toBe(0);

            return Http::response(['ok' => true]);
        }

        return Http::response(['ok' => true, 'ts' => '1700.4']);
    });

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);

    expect($sent->id)->toBe('1700.4')
        ->and($consumed)->toBe(1);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.appendStream'));
});

it('stops an acquired stream and preserves append failures without replaying deltas', function (): void {
    config()->set('converse.streaming.interval', 0);
    $consumed = 0;
    $deltas = (function () use (&$consumed): iterable {
        $consumed++;
        yield 'Hello';
        $consumed++;
        yield ' again';
    })();

    Http::fake(fn ($request) => match (true) {
        str_ends_with($request->url(), '/chat.startStream') => Http::response(['ok' => true, 'ts' => '1700.3']),
        str_ends_with($request->url(), '/chat.appendStream') => Http::response(['ok' => false, 'error' => 'append_failed']),
        default => Http::response(['ok' => false, 'error' => 'cleanup_failed']),
    });

    expect(function () use ($deltas): void {
        $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);
        test()->fail('Expected native streaming to fail.');
    })->toThrow(RuntimeException::class, 'append_failed')
        ->and($consumed)->toBe(1);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
});

it('stops an acquired stream and preserves generator failures', function (): void {
    config()->set('converse.streaming.interval', 60_000);
    $deltas = (function (): iterable {
        yield 'Hello';

        throw new RuntimeException('generator_failed');
    })();

    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/chat.startStream')) {
            return Http::response(['ok' => true, 'ts' => '1700.3']);
        }

        return Http::response(['ok' => false, 'error' => 'cleanup_failed']);
    });

    expect(function () use ($deltas): void {
        $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);
        test()->fail('Expected the delta generator to fail.');
    })->toThrow(RuntimeException::class, 'generator_failed');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
});
