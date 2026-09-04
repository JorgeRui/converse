<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Terminal;

use Illuminate\Support\Collection;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Markdown;
use Symfony\Component\Console\Formatter\OutputFormatter;

class TextRenderer
{
    protected const int RULE_WIDTH = 40;

    public static function render(Card|Markdown|string $content): string
    {
        if (! $content instanceof Card) {
            return static::escape((string) $content);
        }

        $content->validate();

        $rendered = collect([static::header($content)])
            ->concat($content->children()->map(static::element(...)))
            ->push(static::controls(static::actions($content)))
            ->filter(fn (string $part): bool => $part !== '')
            ->implode("\n\n");

        return $rendered === '' ? static::escape($content->fallbackText()) : $rendered;
    }

    /** @return Collection<int, TerminalAction> */
    public static function actions(Card $card): Collection
    {
        return static::gather($card->children());
    }

    protected static function header(Card $card): string
    {
        return collect([
            $card->title() === null ? '' : '<options=bold>'.static::escape($card->title()).'</>',
            $card->subtitle() === null ? '' : '<fg=gray>'.static::escape($card->subtitle()).'</>',
        ])->filter(fn (string $line): bool => $line !== '')->implode("\n");
    }

    /** @param  Collection<int, TerminalAction>  $actions */
    protected static function controls(Collection $actions): string
    {
        return $actions
            ->map(fn (TerminalAction $action, int $index): string => '<fg=yellow>['.($index + 1).']</> '.static::escape($action->label()))
            ->implode("\n");
    }

    protected static function element(CardElement $element): string
    {
        if ($element instanceof Text) {
            return static::escape($element->text());
        }

        if ($element instanceof Divider) {
            return '<fg=gray>'.str_repeat('─', static::RULE_WIDTH).'</>';
        }

        if ($element instanceof Image) {
            return '<fg=gray>[image]</> '.static::escape($element->fallbackText());
        }

        if ($element instanceof CardLink) {
            return static::escape($element->label()).' <fg=gray>'.static::escape($element->url()).'</>';
        }

        if ($element instanceof Fields) {
            return $element->children()
                ->map(fn (Field $field): string => '<fg=gray>'.static::escape($field->label()).':</> '.static::escape($field->value()))
                ->implode("\n");
        }

        if ($element instanceof Table) {
            return static::table($element);
        }

        if ($element instanceof Section) {
            return $element->children()
                ->map(static::element(...))
                ->filter(fn (string $part): bool => $part !== '')
                ->implode("\n\n");
        }

        return '';
    }

    protected static function table(Table $table): string
    {
        $rows = $table->rows()->prepend($table->headers())->values();

        $widths = array_map(
            fn (int $column): int => (int) $rows->map(fn (array $row): int => mb_strwidth($row[$column]))->max(),
            array_keys($table->headers()),
        );

        $lines = $rows->map(fn (array $row): string => static::escape(rtrim(collect($row)
            ->map(fn (string $cell, int $column): string => $cell.str_repeat(' ', $widths[$column] - mb_strwidth($cell)))
            ->implode('  '))));

        return collect(['<options=bold>'.($lines->first()).'</>'])
            ->concat($lines->skip(1))
            ->push($table->caption() === null ? '' : '<fg=gray>'.static::escape($table->caption()).'</>')
            ->filter(fn (string $line): bool => $line !== '')
            ->implode("\n");
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return Collection<int, TerminalAction>
     */
    protected static function gather(Collection $elements): Collection
    {
        return $elements->flatMap(function (CardElement $element): Collection {
            if ($element instanceof Section) {
                return static::gather($element->children());
            }

            return $element instanceof Actions
                ? $element->children()->flatMap(static::control(...))
                : collect();
        })->values();
    }

    /** @return Collection<int, TerminalAction> */
    protected static function control(ActionElement $element): Collection
    {
        if ($element instanceof Select) {
            return $element->options()->map(fn (Option $option): TerminalAction => new TerminalAction(
                $element->label() === null ? $option->label() : $element->label().': '.$option->label(),
                $element->id(),
                $option->value(),
            ));
        }

        if ($element instanceof Button) {
            return collect([new TerminalAction($element->label(), $element->id(), $element->value(), $element->url())]);
        }

        return collect([new TerminalAction(
            $element->fallbackText(),
            url: $element instanceof LinkButton ? $element->url() : null,
        )]);
    }

    protected static function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }
}
