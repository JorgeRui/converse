<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Select;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects an empty option label', function (): void {
    Select::make('priority')->option('', 'high');
})->throws(InvalidCardException::class, 'option labels and values must not be empty');

it('rejects an empty option description', function (): void {
    Select::make('priority')->option('High', 'high', '');
})->throws(InvalidCardException::class, 'option labels and values must not be empty');
