<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;

it('posts markdown using each platform native format', function (string $connection, string $url, string $field): void {
    Http::fake([$url => Http::response(match ($connection) {
        'slack' => ['ok' => true, 'ts' => '1700.1'],
        'telegram' => ['ok' => true, 'result' => ['message_id' => 1]],
        'discord' => ['id' => '1'],
    })]);

    Converse::thread($connection, 'C123')->send(Markdown::make('**Important**'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), $url)
        && $request[$field] === '**Important**');
})->with([
    ['slack', 'chat.postMessage', 'markdown_text'],
    ['telegram', 'sendMessage', 'text'],
    ['discord', 'channels/C123/messages', 'content'],
]);

it('builds standard markdown', function (): void {
    $markdown = Markdown::join([
        Markdown::bold('Important'),
        Markdown::italic('details'),
        Markdown::link('https://laravel.com', 'Laravel'),
        Markdown::codeBlock('echo "Hello";', 'php'),
    ]);

    expect((string) $markdown)->toBe("**Important**\n_details_\n[Laravel](https://laravel.com)\n```php\necho \"Hello\";\n```");
});
