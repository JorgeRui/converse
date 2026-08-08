<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;

class KeyboardRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        if (isset($card->raw['telegram'])) {
            return $card->raw['telegram'];
        }

        $text = collect([
            $card->title !== null ? "*{$card->title}*" : null,
            $card->text,
        ])->filter();

        $fields = collect($card->fields)
            ->map(fn (string $value, string $label): string => "{$label}: {$value}")
            ->values();

        $params = ['text' => $text->merge($fields)->implode("\n")];

        if ($card->actions !== []) {
            $params['reply_markup'] = [
                'inline_keyboard' => [collect($card->actions)
                    ->map(fn (Button $button): array => [
                        'text' => $button->label,
                        'callback_data' => $button->value === null ? $button->id : "{$button->id}|{$button->value}",
                    ])
                    ->all()],
            ];
        }

        return $params;
    }
}
