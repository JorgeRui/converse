<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetThreadMessages;

it('fails closed outside an active Converse agent context', function (): void {
    new GetThreadMessages(app(AgentContext::class))->handle(new Request);
})->throws(RuntimeException::class, 'only be used while handling');
