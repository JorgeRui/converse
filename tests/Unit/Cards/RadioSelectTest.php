<?php

declare(strict_types=1);

use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Exceptions\InvalidCardException;

function radioWith(int $options): RadioSelect
{
    $select = RadioSelect::make('priority');

    for ($index = 1; $index <= $options; $index++) {
        $select = $select->option("Option {$index}", (string) $index);
    }

    return $select;
}

it('rejects a radio select beyond the platform option limit', function (): void {
    radioWith(11)->validate();
})->throws(InvalidCardException::class, 'radio selects support at most 10 options');

it('keeps a radio select at exactly the platform option limit', function (): void {
    $select = radioWith(10);

    $select->validate();

    expect($select->options())->toHaveCount(10);
});

it('still enforces the inherited select rules', function (): void {
    radioWith(0)->validate();
})->throws(InvalidCardException::class, 'between 1 and 100 options');
