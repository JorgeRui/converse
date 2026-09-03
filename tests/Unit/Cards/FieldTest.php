<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Exceptions\InvalidCardException;

it('renders a field as a labelled line of fallback text', function (): void {
    expect(Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120'))->fallbackText())
        ->toBe("Customer: Jane\nTotal: \$120");
});

it('rejects an empty field label', function (): void {
    Field::make('', 'Jane');
})->throws(InvalidCardException::class, 'field labels and values must not be empty');

it('rejects an empty field value', function (): void {
    Field::make('Customer', '');
})->throws(InvalidCardException::class, 'field labels and values must not be empty');

it('rejects a field group without fields', function (): void {
    Fields::make();
})->throws(InvalidCardException::class, 'between 1 and 25 fields');

it('hands out a fresh field collection that callers cannot write back into', function (): void {
    $fields = Fields::make(Field::make('Customer', 'Jane'));

    $fields->children()->shift();

    expect($fields->children())->toHaveCount(1);
});
