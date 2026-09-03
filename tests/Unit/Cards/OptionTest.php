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

it('rejects an option label beyond the platform limit', function (): void {
    Select::make('priority')->option(str_repeat('a', 76), 'high');
})->throws(InvalidCardException::class, 'option text must not exceed 75 characters');

it('rejects an option value beyond the platform limit', function (): void {
    Select::make('priority')->option('High', str_repeat('a', 76));
})->throws(InvalidCardException::class, 'option text must not exceed 75 characters');

it('rejects an option description beyond the platform limit', function (): void {
    Select::make('priority')->option('High', 'high', str_repeat('a', 76));
})->throws(InvalidCardException::class, 'option text must not exceed 75 characters');

it('keeps an option at exactly the platform limit', function (): void {
    expect(Select::make('priority')->option(str_repeat('a', 75), 'high')->options())->toHaveCount(1);
});
