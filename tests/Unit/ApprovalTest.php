<?php

declare(strict_types=1);

use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Text;

it('renders the approval as a card with approve and reject buttons', function (): void {
    $approval = new Approval('secret', [
        new ApprovalTool('call-1', 'deleteDeployment'),
        new ApprovalTool('call-2', 'restartServer', ['id' => 7], 'Production'),
    ]);

    $card = $approval->toCard();
    [$text, $actions] = $card->children();

    expect($card->title())->toBe('Approval required')
        ->and($text)->toBeInstanceOf(Text::class)
        ->and($text->fallbackText())->toBe('The agent wants to use: deleteDeployment, restartServer')
        ->and($actions)->toBeInstanceOf(Actions::class)
        ->and($actions->children())->each->toBeInstanceOf(Button::class)
        ->and($actions->children()[0]->id())->toBe(Approval::APPROVE_ACTION)
        ->and($actions->children()[0]->value())->toBe('secret')
        ->and($actions->children()[1]->id())->toBe(Approval::REJECT_ACTION)
        ->and($actions->children()[1]->value())->toBe('secret');
});

it('serializes the token and every tool', function (): void {
    $approval = new Approval('secret', [new ApprovalTool('call-1', 'refund', ['order' => 42], 'Large refund')]);

    expect(json_decode(json_encode($approval), true))->toBe([
        'token' => 'secret',
        'tools' => [['id' => 'call-1', 'name' => 'refund', 'arguments' => ['order' => 42], 'reason' => 'Large refund']],
    ])
        ->and(Approval::decisionCard(true)->title())->toBe('Approved tool request')
        ->and(Approval::decisionCard(false)->title())->toBe('Rejected tool request');
});

it('exposes every detail of a tool awaiting approval', function (): void {
    $tool = new ApprovalTool('call-1', 'refund', ['order' => 42], 'Large refund');

    expect($tool->id())->toBe('call-1')
        ->and($tool->name())->toBe('refund')
        ->and($tool->arguments())->toBe(['order' => 42])
        ->and($tool->reason())->toBe('Large refund')
        ->and(json_encode($tool))->toBe('{"id":"call-1","name":"refund","arguments":{"order":42},"reason":"Large refund"}');
});
