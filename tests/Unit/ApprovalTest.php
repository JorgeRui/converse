<?php

declare(strict_types=1);

use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;

it('serializes the token and every tool', function (): void {
    $approval = new Approval('secret', [new ApprovalTool('call-1', 'refund', ['order' => 42], 'Large refund')]);

    expect(json_decode(json_encode($approval), true))->toBe([
        'token' => 'secret',
        'tools' => [['id' => 'call-1', 'name' => 'refund', 'arguments' => ['order' => 42], 'reason' => 'Large refund']],
    ])
        ->and($approval->summary())->toBe('Approval required');
});

it('builds a decision for every tool awaiting approval', function (): void {
    $approval = new Approval('secret', [
        new ApprovalTool('call-1', 'deleteDeployment'),
        new ApprovalTool('call-2', 'restartServer'),
    ]);

    expect($approval->decisions(true))->toBe(['call-1' => true, 'call-2' => true])
        ->and($approval->decisions(false))->toBe(['call-1' => false, 'call-2' => false]);
});

it('summarizes a decision map', function (): void {
    expect(Approval::decisionSummary(['a' => true, 'b' => true]))->toBe('Approved tool request')
        ->and(Approval::decisionSummary(['a' => false, 'b' => false]))->toBe('Rejected tool request')
        ->and(Approval::decisionSummary(['a' => true, 'b' => false]))->toBe('Resolved tool request');
});

it('treats a decision map as approved only when every tool was approved', function (): void {
    expect(Approval::wasApproved(['a' => true, 'b' => true]))->toBeTrue()
        ->and(Approval::wasApproved(['a' => true, 'b' => false]))->toBeFalse()
        ->and(Approval::wasApproved([]))->toBeFalse();
});

it('reads a decision from a plain text reply', function (string $reply, ?bool $expected): void {
    expect(Approval::decisionFromReply($reply))->toBe($expected);
})->with([
    ['yes', true],
    ['Yes!', true],
    ['  APPROVE ', true],
    ['ok.', true],
    ['no', false],
    ['Cancel', false],
    ['reject', false],
    ['yes, but only the first one', null],
    ['<@UBOT> approve', true],
    ['@converse[bot] reject', false],
    ['@converse @janedoe yes', true],
    ['what does that tool do?', null],
    ['', null],
]);

it('exposes every detail of a tool awaiting approval', function (): void {
    $tool = new ApprovalTool('call-1', 'refund', ['order' => 42], 'Large refund');

    expect($tool->id())->toBe('call-1')
        ->and($tool->name())->toBe('refund')
        ->and($tool->arguments())->toBe(['order' => 42])
        ->and($tool->reason())->toBe('Large refund')
        ->and(json_encode($tool))->toBe('{"id":"call-1","name":"refund","arguments":{"order":42},"reason":"Large refund"}');
});
