<?php

declare(strict_types=1);

use Laravel\Converse\Casts\AsThreadId;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Laravel\Converse\Models\Thread;
use Laravel\Converse\ValueObjects\ThreadId;

it('casts a null external ID to null', function (): void {
    expect(new AsThreadId()->get(new Thread, 'external_id', null, []))->toBeNull();
});

it('requires the connection attribute to hydrate a thread ID', function (): void {
    new AsThreadId()->get(new Thread, 'external_id', 'C1:T1', []);
})->throws(InvalidIdentifierException::class, 'The [connection] attribute must be selected to cast [external_id].');

it('passes an already encoded external ID through unchanged', function (): void {
    expect(new AsThreadId()->set(new Thread, 'external_id', 'C1:T1', []))->toBe(['external_id' => 'C1:T1']);
});

it('rejects a value that is not a thread ID', function (): void {
    new AsThreadId()->set(new Thread, 'external_id', 42, []);
})->throws(InvalidIdentifierException::class, 'must be a [Laravel\Converse\ValueObjects\ThreadId] instance');

it('splits a thread ID into its connection and external ID columns', function (): void {
    expect(new AsThreadId()->set(new Thread, 'external_id', new ThreadId('slack', 'C1', 'T1'), []))
        ->toBe(['connection' => 'slack', 'external_id' => 'C1:T1']);
});
