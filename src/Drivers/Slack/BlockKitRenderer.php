<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;

class BlockKitRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        if (isset($card->raw['slack'])) {
            return $card->raw['slack'];
        }

        $blocks = [];

        if ($card->title !== null) {
            $blocks[] = ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $card->title]];
        }

        if ($card->text !== null) {
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $card->text]];
        }

        if ($card->fields !== []) {
            $blocks[] = [
                'type' => 'section',
                'fields' => collect($card->fields)
                    ->map(fn (string $value, string $label): array => ['type' => 'mrkdwn', 'text' => "*{$label}*\n{$value}"])
                    ->values()
                    ->all(),
            ];
        }

        if ($card->actions !== []) {
            $blocks[] = [
                'type' => 'actions',
                'elements' => collect($card->actions)
                    ->map(fn (Button $button): array => array_filter([
                        'type' => 'button',
                        'action_id' => $button->id,
                        'text' => ['type' => 'plain_text', 'text' => $button->label],
                        'value' => $button->value,
                        'style' => $button->style === 'default' ? null : $button->style,
                    ]))
                    ->all(),
            ];
        }

        return ['blocks' => $blocks, 'text' => $card->fallbackText()];
    }
}
