<?php

declare(strict_types=1);

use Laravel\Converse\Cards\LinkButton;

it('rejects an empty link button label', function (): void {
    LinkButton::make('')->url('https://example.com')->validate();
})->throws(InvalidArgumentException::class, 'link button label must not be empty');

it('rejects a link button URL that is not absolute HTTP', function (): void {
    LinkButton::make('Open')->url('example.com')->validate();
})->throws(InvalidArgumentException::class, 'link button URL must be an absolute HTTP URL');
