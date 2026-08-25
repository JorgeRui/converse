<?php

declare(strict_types=1);

use Laravel\Converse\Streaming\StreamRelay;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\ValueObjects\ThreadId;

it('posts a placeholder, edits, and flushes the final text', function (): void {
    $driver = new ConverseFake;

    $relay = new StreamRelay($driver, new ThreadId('fake', 'C1'), 0);

    $sent = $relay->relay(['Hello', ' ', 'world']);

    expect($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['content'])->toBe('…')
        ->and($driver->edited)->toHaveCount(3)
        ->and(end($driver->edited)['content'])->toBe('Hello world')
        ->and($sent->id)->toBe('fake-1');
});

it('throttles intermediate edits but always sends the final text', function (): void {
    $driver = new ConverseFake;

    $relay = new StreamRelay($driver, new ThreadId('fake', 'C1'), 60_000);

    $relay->relay(['a', 'b', 'c']);

    expect($driver->edited)->toHaveCount(1)
        ->and($driver->edited[0]['content'])->toBe('abc');
});

it('repairs unclosed markdown mid-stream but not in the final text', function (): void {
    $driver = new ConverseFake;

    $relay = new StreamRelay($driver, new ThreadId('fake', 'C1'), 0);

    $relay->relay(['```php', "\necho 1;"]);

    expect($driver->edited)->toHaveCount(3)
        ->and($driver->edited[0]['content'])->toBe("```php\n```")
        ->and($driver->edited[1]['content'])->toBe("```php\necho 1;\n```")
        ->and(end($driver->edited)['content'])->toBe("```php\necho 1;");
});

it('repairs unclosed bold and inline code', function (): void {
    $driver = new ConverseFake;

    $relay = new StreamRelay($driver, new ThreadId('fake', 'C1'), 0);

    $relay->relay(['**bold', ' and `code']);

    expect($driver->edited)->toHaveCount(3)
        ->and($driver->edited[0]['content'])->toBe('**bold**')
        ->and($driver->edited[1]['content'])->toBe('**bold and `code**`');
});

it('leaves the placeholder when the stream is empty', function (): void {
    $driver = new ConverseFake;

    $relay = new StreamRelay($driver, new ThreadId('fake', 'C1'), 0);

    $sent = $relay->relay([]);

    expect($driver->sent)->toHaveCount(1)
        ->and($driver->edited)->toBeEmpty()
        ->and($sent->id)->toBe('fake-1');
});
