<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github;

use Illuminate\Support\Str;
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

class CardRenderer
{
    public static function render(Card $card): string
    {
        $card->validate();

        $blocks = collect([
            $card->title() === null ? '' : '**'.$card->title().'**',
            $card->subtitle() === null ? '' : '_'.$card->subtitle().'_',
        ])
            ->concat($card->children()->map(static::element(...)))
            ->filter(fn (string $block): bool => $block !== '');

        return $blocks->isEmpty() ? $card->fallbackText() : $blocks->implode("\n\n");
    }

    protected static function element(CardElement $element): string
    {
        return match (true) {
            $element instanceof Text => $element->text(),
            $element instanceof Divider => '---',
            $element instanceof Image => '!['.static::escape($element->alt() ?? '').']('.$element->url().')',
            $element instanceof CardLink => static::link($element->label(), $element->url()),
            $element instanceof Fields => $element->children()
                ->map(fn (Field $field): string => '- **'.$field->label().':** '.$field->value())
                ->implode("\n"),
            $element instanceof Table => static::table($element),
            $element instanceof Actions => $element->children()->map(static::control(...))->implode("\n"),
            $element instanceof Section => static::section($element),
            default => '',
        };
    }

    protected static function section(Section $section): string
    {
        return $section->children()
            ->map(static::element(...))
            ->filter(fn (string $block): bool => $block !== '')
            ->implode("\n\n");
    }

    protected static function table(Table $table): string
    {
        $rows = collect([static::row($table->headers())])
            ->push('|'.str_repeat(' --- |', count($table->headers())))
            ->concat($table->rows()->map(static::row(...)))
            ->implode("\n");

        return $table->caption() === null ? $rows : $rows."\n\n_".$table->caption().'_';
    }

    /**
     * @param  array<int, string>  $cells
     */
    protected static function row(array $cells): string
    {
        return '| '.collect($cells)
            ->map(fn (string $cell): string => Str::replace(['|', "\n"], ['\|', ' '], $cell))
            ->implode(' | ').' |';
    }

    protected static function control(ActionElement $element): string
    {
        if ($element instanceof LinkButton) {
            return '- '.static::link($element->label(), $element->url());
        }

        if ($element instanceof Button) {
            return '- '.($element->url() === null
                ? '**'.$element->label().'**'
                : static::link($element->label(), $element->url()));
        }

        return $element instanceof Select ? static::options($element) : '- **'.$element->fallbackText().'**';
    }

    protected static function options(Select $select): string
    {
        return $select->options()
            ->map(fn (Option $option): string => '- **'.($select->label() === null
                ? $option->label()
                : $select->label().': '.$option->label()).'**')
            ->implode("\n");
    }

    protected static function link(string $label, string $url): string
    {
        return '['.static::escape($label).']('.$url.')';
    }

    protected static function escape(string $text): string
    {
        return Str::replace(['[', ']'], ['\[', '\]'], $text);
    }
}
