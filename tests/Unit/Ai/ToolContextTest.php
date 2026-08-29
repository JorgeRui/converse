<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Exceptions\ShouldNotHappenException;

it('fails closed outside an active Converse agent context', function (): void {
    new ListMessages()->handle(new Request);
})->throws(ShouldNotHappenException::class, 'only be used while handling');
