<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Table;

it('rejects rows that do not match the header column count', function (): void {
    Table::make()->headers(['A', 'B'])->row(['only one'])->validate();
})->throws(InvalidArgumentException::class, 'column count');
