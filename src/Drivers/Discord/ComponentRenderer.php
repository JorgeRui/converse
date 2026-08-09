<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Illuminate\Support\Str;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use RuntimeException;

class ComponentRenderer
{
    protected const array STYLES = ['default' => 2, 'primary' => 1, 'danger' => 4];

    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        $card->validate();

        if (isset($card->raw['discord'])) {
            return $card->raw['discord'];
        }

        $description = collect([
            $card->subtitle === null ? null : "*{$card->subtitle}*",
            $card->text,
        ])->filter(fn (?string $value): bool => $value !== null)->implode("\n\n");
        self::validateContent($card, $description);
        $embed = array_filter([
            'title' => $card->title,
            'description' => $description === '' ? null : $description,
            'image' => $card->imageUrl === null ? null : ['url' => $card->imageUrl],
            'fields' => $card->fields === [] ? null : collect($card->fields)
                ->map(fn (string $value, string $label): array => ['name' => $label, 'value' => $value, 'inline' => Str::length($value) <= 80])
                ->values()
                ->all(),
        ], fn (mixed $value): bool => $value !== null);

        if ($embed !== []) {
            $embed['color'] = 0x5865F2;
        }

        $payload = $embed === [] ? [] : ['embeds' => [$embed]];

        $buttons = array_map(self::button(...), $card->actions);
        $customIds = array_column($buttons, 'custom_id');

        if (count($customIds) !== count(array_unique($customIds))) {
            throw new RuntimeException('Discord card action custom IDs must be unique within a message.');
        }

        foreach (array_chunk($buttons, 5) as $row) {
            $payload['components'][] = [
                'type' => 1,
                'components' => $row,
            ];
        }

        if ($payload === []) {
            throw new RuntimeException('A Discord card must contain visible content or actions.');
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    protected static function button(Button $button): array
    {
        $customId = $button->value === null ? $button->id : "{$button->id}|{$button->value}";

        if ($button->url === null && Str::length($customId) > 100) {
            throw new RuntimeException("Discord card action [{$button->id}] exceeds the 100 character custom ID limit.");
        }

        if (Str::length($button->label) > 80) {
            throw new RuntimeException("Discord card action [{$button->id}] exceeds the 80 character label limit.");
        }

        if ($button->url !== null) {
            if (Str::length($button->url) > 512) {
                throw new RuntimeException("Discord card action [{$button->id}] exceeds the 512 character URL limit.");
            }

            return ['type' => 2, 'style' => 5, 'label' => $button->label, 'url' => $button->url];
        }

        return [
            'type' => 2,
            'style' => self::STYLES[$button->style],
            'label' => $button->label,
            'custom_id' => $customId,
        ];
    }

    protected static function validateContent(Card $card, string $description): void
    {
        $length = Str::length($card->title ?? '') + Str::length($description);

        if (Str::length($card->title ?? '') > 256
            || Str::length($description) > 4096
            || Str::length($card->imageUrl ?? '') > 2048) {
            throw new RuntimeException('Discord card content exceeds an embed limit.');
        }

        foreach ($card->fields as $label => $value) {
            if (Str::length($label) > 256 || Str::length($value) > 1024) {
                throw new RuntimeException("Discord card field [{$label}] exceeds an embed limit.");
            }

            $length += Str::length($label) + Str::length($value);
        }

        if ($length > 6000) {
            throw new RuntimeException('Discord card content exceeds the 6000 character embed limit.');
        }
    }
}
