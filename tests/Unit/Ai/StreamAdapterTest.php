<?php

declare(strict_types=1);

use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Converse\Ai\StreamAdapter;

it('passes plain strings through', function (): void {
    $adapter = new StreamAdapter;

    expect($adapter->text('hello'))->toBe('hello');
});

it('extracts text deltas from a laravel/ai event stream', function (): void {
    $adapter = new StreamAdapter;

    expect($adapter->text(new TextDelta('1', 'm1', 'Hel', 1)).$adapter->text(new TextDelta('2', 'm1', 'lo', 2)))
        ->toBe('Hello');
});

it('separates multi-step generations with a blank line', function (): void {
    $adapter = new StreamAdapter;

    expect($adapter->text(new TextDelta('1', 'm1', 'Checking…', 1)).$adapter->text(new TextDelta('2', 'm2', 'Done.', 3)))
        ->toBe("Checking…\n\nDone.");
});

it('yields nothing for unsupported values', function (): void {
    $adapter = new StreamAdapter;

    expect($adapter->text(null))->toBeEmpty();
});
