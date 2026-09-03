<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

class MarkdownRenderer
{
    protected const string PLACEHOLDER = "\x1D";

    public static function render(string $markdown): string
    {
        return static::inline(str_replace(static::PLACEHOLDER, '', $markdown));
    }

    protected static function inline(string $markdown): string
    {
        $tokens = [];
        $token = function (string $value) use (&$tokens): string {
            $key = static::PLACEHOLDER.count($tokens).static::PLACEHOLDER;
            $tokens[$key] = $value;

            return $key;
        };

        $markdown = preg_replace_callback('/```([^\n`]*)\n(.*?)```/s', fn (array $match): string => $token('```'.$match[1]."\n".static::escapeCode($match[2]).'```'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/`([^`\n]+)`/', fn (array $match): string => $token('`'.static::escapeCode($match[1]).'`'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/\[([^\]]+)]\(([^)]+)\)/', fn (array $match): string => $token('['.static::inline($match[1]).']('.static::escapeUrl($match[2]).')'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/\*\*(.+?)\*\*/s', fn (array $match): string => $token('*'.static::inline($match[1]).'*'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/~~(.+?)~~/s', fn (array $match): string => $token('~'.static::inline($match[1]).'~'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/(?<!\*)\*([^*\n]+)\*(?!\*)/', fn (array $match): string => $token('_'.static::inline($match[1]).'_'), $markdown) ?? $markdown;
        $markdown = preg_replace_callback('/(?<!\w)_([^_\n]+)_(?!\w)/', fn (array $match): string => $token('_'.static::inline($match[1]).'_'), $markdown) ?? $markdown;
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
