<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Select;

it('rejects an empty option label', function (): void {
    Select::make('priority')->option('', 'high');
})->throws(InvalidArgumentException::class, 'option labels and values must not be empty');

it('rejects an empty option description', function (): void {
    Select::make('priority')->option('High', 'high', '');
})->throws(InvalidArgumentException::class, 'option labels and values must not be empty');
