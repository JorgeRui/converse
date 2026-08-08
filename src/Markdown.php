<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Stringable;

final class Markdown implements Stringable
{
    public function __construct(public readonly string $content) {}

    public static function make(string $content): self
    {
        return new self($content);
    }

    public static function bold(string|self $content): self
    {
        return new self('**'.self::value($content).'**');
    }

    public static function italic(string|self $content): self
    {
        return new self('_'.self::value($content).'_');
    }

    public static function strikethrough(string|self $content): self
    {
        return new self('~~'.self::value($content).'~~');
    }

    public static function inlineCode(string $content): self
    {
        return new self('`'.$content.'`');
    }

    public static function codeBlock(string $content, ?string $language = null): self
    {
        return new self("```{$language}\n{$content}\n```");
    }

    public static function link(string $url, string|self $content, ?string $title = null): self
    {
        $title = $title === null ? '' : ' "'.$title.'"';

        return new self('['.self::value($content)."]({$url}{$title})");
    }

    public static function blockquote(string|self $content): self
    {
        return new self(collect(explode("\n", self::value($content)))
            ->map(fn (string $line): string => '> '.$line)
            ->implode("\n"));
    }

    /**
     * @param  iterable<int, string|self>  $content
     */
    public static function join(iterable $content, string $separator = "\n"): self
    {
        return new self(collect($content)->map(fn (string|self $item): string => self::value($item))->implode($separator));
    }

    public function __toString(): string
    {
        return $this->content;
    }

    protected static function value(string|self $content): string
    {
        return $content instanceof self ? $content->content : $content;
    }
}
