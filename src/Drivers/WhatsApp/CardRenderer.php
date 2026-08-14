<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use RuntimeException;

class CardRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        $card->validate();

        if (isset($card->raw['whatsapp'])) {
            return $card->raw['whatsapp'];
        }

        $body = self::body($card);
        $buttons = array_values(array_filter($card->actions, fn (Button $button): bool => $button->url === null));

        if (count(array_unique(array_map(self::buttonId(...), $buttons))) !== count($buttons)) {
            throw new RuntimeException('WhatsApp card action IDs must be unique within a message.');
        }

        if ($buttons !== []
            && count($buttons) <= 3
            && self::validButtons($buttons)
            && mb_strlen((string) $card->title) <= 60
            && mb_strlen($body) <= 1024) {
            return [
                'type' => 'interactive',
                'interactive' => array_filter([
                    'type' => 'button',
                    'header' => $card->title === null ? null : ['type' => 'text', 'text' => $card->title],
                    'body' => ['text' => $body === '' ? 'Choose an action' : $body],
                    'action' => ['buttons' => array_map(fn (Button $button): array => [
                        'type' => 'reply',
                        'reply' => [
                            'id' => self::buttonId($button),
                            'title' => $button->label,
                        ],
                    ], $buttons)],
                ], fn (mixed $value): bool => $value !== null),
            ];
        }

        return ['type' => 'text', 'text' => ['preview_url' => false, 'body' => self::text($card)]];
    }

    /** @param  array<int, Button>  $buttons */
    protected static function validButtons(array $buttons): bool
    {
        $labels = array_map(fn (Button $button): string => $button->label, $buttons);

        return count(array_unique($labels)) === count($labels)
            && collect($buttons)->every(function (Button $button): bool {
                $id = self::buttonId($button);

                return mb_strlen($button->label) <= 20
                    && strlen($id) <= 256
                    && trim($id) === $id;
            });
    }

    protected static function buttonId(Button $button): string
    {
        return $button->id.($button->value === null ? '' : '|'.$button->value);
    }

    protected static function body(Card $card): string
    {
        $lines = array_filter([
            $card->subtitle,
            $card->text,
            ...array_map(fn (string $value, string $label): string => "*{$label}:* {$value}", $card->fields, array_keys($card->fields)),
            $card->imageUrl,
            ...array_map(fn (Button $button): ?string => $button->url === null ? null : "{$button->label}: {$button->url}", $card->actions),
        ], fn (?string $line): bool => $line !== null && $line !== '');

        return MarkdownRenderer::render(implode("\n", $lines));
    }

    protected static function text(Card $card): string
    {
        return MarkdownRenderer::render(implode("\n", array_filter([
            $card->title === null ? null : "*{$card->title}*",
            self::body($card),
            ...array_map(fn (Button $button): ?string => $button->url === null ? "[{$button->label}]" : null, $card->actions),
        ], fn (?string $line): bool => $line !== null && $line !== '')));
    }
}
