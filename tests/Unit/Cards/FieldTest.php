<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;

it('renders a field as a labelled line of fallback text', function (): void {
    expect(Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120'))->fallbackText())
        ->toBe("Customer: Jane\nTotal: \$120");
});

it('rejects an empty field label', function (): void {
    Field::make('', 'Jane');
})->throws(InvalidArgumentException::class, 'field labels and values must not be empty');

it('rejects an empty field value', function (): void {
    Field::make('Customer', '');
})->throws(InvalidArgumentException::class, 'field labels and values must not be empty');

it('rejects a field group without fields', function (): void {
    Fields::make();
})->throws(InvalidArgumentException::class, 'between 1 and 25 fields');
