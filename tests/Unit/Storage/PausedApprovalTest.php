<?php

declare(strict_types=1);

use Laravel\Converse\Storage\PausedApproval;

it('awaits a reply until told otherwise, leaving the original untouched', function (): void {
    $approval = new PausedApproval(continuation: 'encrypted', user: 'U1', expiresAt: now()->addMinute()->getTimestamp());

    $answered = $approval->withoutAwaitingReply();

    expect($approval->isAwaitingReply())->toBeTrue()
        ->and($answered->isAwaitingReply())->toBeFalse()
        ->and($answered->continuation())->toBe('encrypted')
        ->and($answered->user())->toBe('U1')
        ->and($answered->expiresAt())->toBe($approval->expiresAt());
});

it('expires once its expiry is reached', function (): void {
    $approval = new PausedApproval(continuation: 'encrypted', user: null, expiresAt: now()->addMinute()->getTimestamp());

    expect($approval->isExpired())->toBeFalse();

    $this->travel(1)->minute();

    expect($approval->isExpired())->toBeTrue();
});

it('lets only its user decide, or anyone when it has none', function (): void {
    $expiresAt = now()->addMinute()->getTimestamp();

    expect(new PausedApproval(continuation: 'encrypted', user: 'U1', expiresAt: $expiresAt)->canBeDecidedBy('U1'))->toBeTrue()
        ->and(new PausedApproval(continuation: 'encrypted', user: 'U1', expiresAt: $expiresAt)->canBeDecidedBy('U2'))->toBeFalse()
        ->and(new PausedApproval(continuation: 'encrypted', user: null, expiresAt: $expiresAt)->canBeDecidedBy('U2'))->toBeTrue();
});

it('round trips through its stored array', function (): void {
    $stored = ['continuation' => 'encrypted', 'user' => null, 'expires_at' => 1700000000, 'awaiting_reply' => false];

    expect(json_decode(json_encode(PausedApproval::fromStoredArray($stored)), true))->toBe($stored);
});
