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

class CardRenderer
{
    public static function render(Card|Markdown|string $content, int $width): string
    {
        if (! $content instanceof Card) {
            return static::text((string) $content, $width);
        }

        $content->validate();

        $blocks = collect([static::header($content, $width)])
            ->concat($content->children()->map(fn (CardElement $element): string => static::element($element, $width)))
            ->push(static::controls(static::actions($content)))
            ->filter(fn (string $block): bool => $block !== '');

        return $blocks->isEmpty()
            ? static::text($content->fallbackText(), $width)
            : $blocks->implode(Html::gap());
    }

    /** @return Collection<int, TerminalAction> */
    public static function actions(Card $card): Collection
    {
        return static::gather($card->children());
    }

    protected static function header(Card $card, int $width): string
    {
        return collect([
            $card->title() === null ? '' : static::text($card->title(), $width, 'font-bold'),
            $card->subtitle() === null ? '' : static::text($card->subtitle(), $width, 'text-gray'),
        ])->filter(fn (string $line): bool => $line !== '')->implode('');
    }

    /** @param  Collection<int, TerminalAction>  $actions */
    protected static function controls(Collection $actions): string
    {
        return $actions->map(fn (TerminalAction $action, int $index): string => Html::block(
            '<span class="bg-yellow-600 text-black font-bold px-1">'.($index + 1).'</span>'
                .'<span class="ml-1">'.Html::escape($action->label()).'</span>'
                .($action->url() === null ? '' : '<span class="ml-1 text-gray">'.Html::escape($action->url()).'</span>'),
            'flex',
        ))->implode('');
    }

    protected static function element(CardElement $element, int $width): string
    {
        if ($element instanceof Text) {
            return static::text($element->text(), $width);
        }

        if ($element instanceof Divider) {
            return Html::block('<hr/>', 'text-gray');
        }

        if ($element instanceof Image) {
            return Html::block('<span class="bg-gray-700 text-white px-1">image</span>'
                .'<span class="ml-1 text-gray">'.Html::escape($element->fallbackText()).'</span>', 'flex');
        }

        if ($element instanceof CardLink) {
            return Html::block('<a href="'.Html::escape($element->url()).'">'.Html::escape($element->label()).'</a>'
                .'<span class="ml-1 text-gray">'.Html::escape($element->url()).'</span>', 'flex');
        }

        if ($element instanceof Fields) {
            $label = (int) $element->children()->map(fn (Field $field): int => mb_strwidth($field->label()))->max();

            return $element->children()->map(fn (Field $field): string => Html::block(
                '<span class="text-gray">'.Html::escape(Html::pad($field->label(), $label)).'</span>'
                    .'<span class="ml-2">'.Html::escape($field->value()).'</span>',
                'flex',
            ))->implode('');
        }

        if ($element instanceof Table) {
            return static::table($element);
        }

        if ($element instanceof Section) {
            return $element->children()
                ->map(fn (CardElement $child): string => static::element($child, $width))
                ->filter(fn (string $block): bool => $block !== '')
                ->implode(Html::gap());
        }

        return '';
    }

    protected static function table(Table $table): string
    {
        $widths = static::widths($table);

        $rule = collect($widths)->map(fn (int $width): string => str_repeat('─', $width))->implode('   ');

        return collect([Html::block(Html::escape(static::row($table->headers(), $widths)), 'font-bold')])
            ->push(Html::block(Html::escape($rule), 'text-gray'))
            ->concat($table->rows()->map(fn (array $row): string => Html::block(Html::escape(static::row($row, $widths)))))
            ->push($table->caption() === null ? '' : Html::block(Html::escape($table->caption()), 'text-gray'))
            ->filter(fn (string $line): bool => $line !== '')
            ->implode('');
    }

    /** @return array<int, int> */
    protected static function widths(Table $table): array
    {
        $rows = $table->rows()->prepend($table->headers());

        return array_map(
            fn (int $column): int => (int) $rows->map(fn (array $row): int => mb_strwidth($row[$column]))->max(),
            array_keys($table->headers()),
        );
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<int, int>  $widths
     */
    protected static function row(array $row, array $widths): string
    {
        return rtrim(collect($row)
            ->map(fn (string $cell, int $column): string => Html::pad($cell, $widths[$column]))
            ->implode('   '));
    }

    protected static function text(string $text, int $width, string $classes = ''): string
    {
        return Html::lines($text, $width)
            ->map(fn (string $line): string => Html::block(Html::escape($line), $classes))
            ->implode('');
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
            $element instanceof LinkButton ? $element->label() : $element->fallbackText(),
            url: $element instanceof LinkButton ? $element->url() : null,
        )]);
    }
}
