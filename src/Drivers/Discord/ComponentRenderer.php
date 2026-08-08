<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;

class ComponentRenderer
{
    protected const array STYLES = ['default' => 2, 'primary' => 1, 'danger' => 4];

    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        if (isset($card->raw['discord'])) {
            return $card->raw['discord'];
        }

        $embed = array_filter([
            'title' => $card->title,
            'description' => $card->text,
            'fields' => collect($card->fields)
                ->map(fn (string $value, string $label): array => ['name' => $label, 'value' => $value, 'inline' => true])
                ->values()
                ->all() ?: null,
        ]);

        $payload = ['embeds' => [$embed]];

        if ($card->actions !== []) {
            $payload['components'] = [[
                'type' => 1,
                'components' => collect($card->actions)
                    ->map(fn (Button $button): array => [
                        'type' => 2,
                        'style' => self::STYLES[$button->style],
                        'label' => $button->label,
                        'custom_id' => $button->value === null ? $button->id : "{$button->id}|{$button->value}",
                    ])
                    ->all(),
            ]];
        }

        return $payload;
    }
}
