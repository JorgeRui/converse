<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

class MarkdownRenderer
{
    public static function render(string $markdown): string
    {
        $markdown = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $markdown) ?? $markdown;

        return preg_replace('/~~(.+?)~~/s', '~$1~', $markdown) ?? $markdown;
    }
}
