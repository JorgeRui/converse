<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

class MarkdownRenderer
{
    public static function render(string $markdown): string
    {
        return self::inline($markdown);
    }

    protected static function inline(string $markdown): string
    {
        $tokens = [];
        $token = function (string $value) use (&$tokens): string {
            $key = "\x1D".count($tokens)."\x1D";
            $tokens[$key] = $value;

            return $key;
        };

        $markdown = preg_replace_callback('/```([^\n`]*)\n(.*?)```/s', fn (array $match): string => $token('```'.$match[1]."\n".self::escapeCode($match[2]).'```'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/`([^`\n]+)`/', fn (array $match): string => $token('`'.self::escapeCode($match[1]).'`'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/\[([^\]]+)]\(([^)]+)\)/', fn (array $match): string => $token('['.self::inline($match[1]).']('.self::escapeUrl($match[2]).')'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/\*\*(.+?)\*\*/s', fn (array $match): string => $token('*'.self::inline($match[1]).'*'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/~~(.+?)~~/s', fn (array $match): string => $token('~'.self::inline($match[1]).'~'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/(?<!\*)\*([^*\n]+)\*(?!\*)/', fn (array $match): string => $token('_'.self::inline($match[1]).'_'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/(?<!\w)_([^_\n]+)_(?!\w)/', fn (array $match): string => $token('_'.self::inline($match[1]).'_'), $markdown) ?? $markdown;
        $markdown = preg_replace('/([_*\[\]()~`>#+\-=|{}.!\\\\])/', '\\\\$1', $markdown) ?? $markdown;

        return strtr($markdown, $tokens);
    }

    protected static function escapeCode(string $text): string
    {
        return preg_replace('/([`\\\\])/', '\\\\$1', $text) ?? $text;
    }

    protected static function escapeUrl(string $url): string
    {
        return preg_replace('/([)\\\\])/', '\\\\$1', $url) ?? $url;
    }
}
