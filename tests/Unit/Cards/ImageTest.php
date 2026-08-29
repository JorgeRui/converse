<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Image;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects an image URL that is not absolute HTTP', function (): void {
    Image::make('/local/photo.jpg', 'A photo')->validate();
})->throws(InvalidCardException::class, 'image URL must be an absolute HTTP URL');

it('rejects empty alt text', function (): void {
    Image::make('https://example.com/photo.jpg', '')->validate();
})->throws(InvalidCardException::class, 'alt text must not be empty');

it('falls back to the alt text, then the image URL', function (): void {
    expect(Image::make('https://example.com/photo.jpg', 'A photo')->fallbackText())->toBe('A photo')
        ->and(Image::make('https://example.com/photo.jpg')->fallbackText())->toBe('https://example.com/photo.jpg');
});
