<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Illuminate\Support\Arr;
use Laravel\Converse\Callbacks\CallbackRegistry;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\Divider;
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
    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card->validate();

        app(CallbackRegistry::class)->register($card);

        if (isset($card->raw['whatsapp'])) {
            return $card->raw['whatsapp'];
        }

        $body = self::body($card);
        $actions = self::actions($card->children);
        $selects = array_values(array_filter($actions, fn (Button|LinkButton|Select $action): bool => $action instanceof Select));
        $buttons = array_values(array_filter($actions, fn (Button|LinkButton|Select $action): bool => $action instanceof Button && $action->url === null));

        if (count($selects) === 1 && count($actions) === 1 && count($selects[0]->options) <= 10 && mb_strlen($body) <= 1024) {
            $select = $selects[0];

            return ['type' => 'interactive', 'interactive' => Arr::whereNotNull([
                'type' => 'list',
                'header' => $card->title === null ? null : ['type' => 'text', 'text' => $card->title],
                'body' => ['text' => $body === '' ? ($select->label ?? 'Choose an option') : $body],
                'action' => [
                    'button' => $select->label ?? $select->placeholder ?? 'Choose',
                    'sections' => [['rows' => array_map(fn (Option $option): array => Arr::whereNotNull(['id' => $select->id.'|'.$option->value, 'title' => $option->label, 'description' => $option->description]), $select->options)]],
                ],
            ])];
        }

        if ($buttons !== [] && count($buttons) === count($actions) && count($buttons) <= 3 && mb_strlen($body) <= 1024 && collect($buttons)->every(fn (Button $button): bool => mb_strlen($button->label) <= 20 && strlen($button->id.($button->value === null ? '' : '|'.$button->value)) <= 256)) {
            return ['type' => 'interactive', 'interactive' => Arr::whereNotNull([
                'type' => 'button',
                'header' => $card->title === null ? null : ['type' => 'text', 'text' => $card->title],
                'body' => ['text' => $body === '' ? 'Choose an action' : $body],
                'action' => ['buttons' => array_map(fn (Button $button): array => ['type' => 'reply', 'reply' => ['id' => $button->id.($button->value === null ? '' : '|'.$button->value), 'title' => $button->label]], $buttons)],
            ])];
        }

        $lines = array_filter([$card->title === null ? null : "*{$card->title}*", $body, self::actionFallback($actions)]);

        return ['type' => 'text', 'text' => ['preview_url' => false, 'body' => MarkdownRenderer::render(implode("\n", $lines))]];
    }

    protected static function body(Card $card): string
    {
        $parts = array_filter([$card->subtitle, ...array_map(self::element(...), $card->children)]);

        return MarkdownRenderer::render(implode("\n", $parts));
    }

    protected static function element(CardElement $element): string
    {
        if ($element instanceof Text) {
            return $element->text;
        }

        if ($element instanceof Image) {
            return $element->fallbackText();
        }

        if ($element instanceof Divider) {
            return '---';
        }

        if ($element instanceof CardLink || $element instanceof Table || $element instanceof Fields) {
            return $element->fallbackText();
        }

        if ($element instanceof Section) {
            return implode("\n", array_filter(array_map(self::element(...), $element->children)));
        }

        return '';
    }

    /**
     * @param  array<int, CardElement>  $elements
     * @return array<int, Button|LinkButton|Select>
     */
    protected static function actions(array $elements): array
    {
        $actions = [];

        foreach ($elements as $element) {
            if ($element instanceof Actions) {
                foreach ($element->children as $action) {
                    if ($action instanceof Button || $action instanceof LinkButton || $action instanceof Select) {
                        $actions[] = $action;
                    }
                }
            } elseif ($element instanceof Section) {
                array_push($actions, ...self::actions($element->children));
            }
        }

        return $actions;
    }

    /** @param array<int, Button|LinkButton|Select> $actions */
    protected static function actionFallback(array $actions): string
    {
        $lines = [];

        foreach ($actions as $action) {
            if ($action instanceof Select) {
                $lines[] = $action->label ?? 'Choose an option';

                foreach ($action->options as $index => $option) {
                    $lines[] = ($index + 1).'. '.$option->label;
                }
            } else {
                $lines[] = $action instanceof LinkButton || $action->url !== null ? $action->fallbackText() : "[{$action->label}]";
            }
        }

        return implode("\n", $lines);
    }
}
