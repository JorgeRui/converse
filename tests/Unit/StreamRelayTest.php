<?php

declare(strict_types=1);

use Laravel\Converse\Streaming\StreamRelay;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    $this->driver = new ConverseFake;
    $this->threadId = new ThreadId('fake', 'C1');
});

it('posts a placeholder, edits, and flushes the final text', function (): void {
    $relay = new StreamRelay($this->driver, $this->threadId, 0);

    $sent = $relay->relay(['Hello', ' ', 'world']);

    expect($this->driver->sent)->toHaveCount(1)
        ->and($this->driver->sent[0]['content'])->toBe('…')
        ->and($this->driver->edited)->toHaveCount(3)
        ->and(end($this->driver->edited)['content'])->toBe('Hello world')
        ->and($sent->id)->toBe('fake-1');
});

it('throttles intermediate edits but always sends the final text', function (): void {
    $relay = new StreamRelay($this->driver, $this->threadId, 60_000);

    $relay->relay(['a', 'b', 'c']);

    expect($this->driver->edited)->toHaveCount(1)
        ->and($this->driver->edited[0]['content'])->toBe('abc');
});

it('repairs unclosed markdown mid-stream but not in the final text', function (): void {
    $relay = new StreamRelay($this->driver, $this->threadId, 0);

    $relay->relay(['```php', "\necho 1;"]);

    expect($this->driver->edited)->toHaveCount(3)
        ->and($this->driver->edited[0]['content'])->toBe("```php\n```")
        ->and($this->driver->edited[1]['content'])->toBe("```php\necho 1;\n```")
        ->and(end($this->driver->edited)['content'])->toBe("```php\necho 1;");
});

it('repairs unclosed bold and inline code', function (): void {
    $relay = new StreamRelay($this->driver, $this->threadId, 0);

    $relay->relay(['**bold', ' and `code']);

    expect($this->driver->edited)->toHaveCount(3)
        ->and($this->driver->edited[0]['content'])->toBe('**bold**')
        ->and($this->driver->edited[1]['content'])->toBe('**bold and `code**`');
});

it('leaves the placeholder when the stream is empty', function (): void {
    $relay = new StreamRelay($this->driver, $this->threadId, 0);

    $sent = $relay->relay([]);

    expect($this->driver->sent)->toHaveCount(1)
        ->and($this->driver->edited)->toBeEmpty()
        ->and($sent->id)->toBe('fake-1');
});
