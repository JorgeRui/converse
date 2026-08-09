<?php

declare(strict_types=1);

use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Messages;
use Laravel\Converse\Ai\Tools\React;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Facades\Converse;

it('builds explicit current-thread tools with safe approval defaults', function (): void {
    $tools = iterator_to_array(Converse::tools()->messages()->send()->react(requireApproval: false));

    expect($tools)->toHaveCount(3)
        ->and($tools[0])->toBeInstanceOf(Messages::class)
        ->and($tools[1])->toBeInstanceOf(SendMessage::class)
        ->and($tools[2])->toBeInstanceOf(React::class)
        ->and($tools[1])->toBeInstanceOf(Approvable::class)
        ->and($tools[1]->shouldRequestApproval(new Request))->not->toBeNull()
        ->and($tools[2]->shouldRequestApproval(new Request))->toBeNull();
});

it('fails closed outside an active Converse agent context', function (): void {
    $tool = new Messages(app(AgentContext::class));

    $tool->handle(new Request);
})->throws(RuntimeException::class, 'only be used while handling');
