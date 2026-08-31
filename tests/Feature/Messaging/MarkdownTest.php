<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\ThreadId;

it('posts markdown using each platform native format', function (string $connection, string $url, string $field, string $expected): void {
    Http::fake([$url => Http::response(match ($connection) {
        'slack' => ['ok' => true, 'ts' => '1700.1'],
        'telegram' => ['ok' => true, 'result' => ['message_id' => 1]],
    })]);

    Converse::threadFor(new ThreadId($connection, 'C123'))->send(Markdown::make('**Important**'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), $url)
        && data_get($request->data(), $field) === $expected);
})->with([
    ['slack', 'chat.postMessage', 'markdown_text', '**Important**'],
    ['telegram', 'sendMessage', 'text', '*Important*'],
]);
