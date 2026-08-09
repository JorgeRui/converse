<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Telegram\MarkdownRenderer;

it('converts common Markdown to Telegram MarkdownV2', function (): void {
    expect(MarkdownRenderer::render('**Important**: use `php artisan`!'))
        ->toBe('*Important*: use `php artisan`\!');
});

it('escapes Telegram MarkdownV2 control characters in plain text', function (): void {
    expect(MarkdownRenderer::render('Version 1.2 - ready'))
        ->toBe('Version 1\.2 \- ready');
});
