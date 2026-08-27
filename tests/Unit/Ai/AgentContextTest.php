<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\ListMessages;

it('fails closed outside an active Converse agent context', function (): void {
    new ListMessages()->handle(new Request);
})->throws(RuntimeException::class, 'only be used while handling');
