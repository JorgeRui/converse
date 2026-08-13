<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Illuminate\Support\Str;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use RuntimeException;

class ComponentRenderer
{
    public const int FLAG = 1 << 15;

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

        $components = [];

        if ($card->title !== null) {
            $components[] = ['type' => 10, 'content' => '# '.$card->title];
        }

        if ($card->subtitle !== null) {
            $components[] = ['type' => 10, 'content' => '-# '.$card->subtitle];
        }

        if ($card->imageUrl !== null) {
            $components[] = [
                'type' => 12,
                'items' => [[
                    'media' => ['url' => $card->imageUrl],
                    ...($card->imageAlt === null ? [] : ['description' => $card->imageAlt]),
                ]],
            ];
        }

        if ($card->text !== null) {
            $components[] = ['type' => 10, 'content' => $card->text];
        }

        if ($card->fields !== []) {
            $components[] = [
                'type' => 10,
                'content' => collect($card->fields)
                    ->map(fn (string $value, string $label): string => "**{$label}**\n{$value}")
                    ->implode("\n\n"),
            ];
        }

        if ($card->divider && $components !== []) {
            $components[] = ['type' => 14, 'divider' => true, 'spacing' => 1];
        }

        $buttons = array_map(self::button(...), $card->actions);
        $customIds = array_column($buttons, 'custom_id');

        if (count($customIds) !== count(array_unique($customIds))) {
            throw new RuntimeException('Discord card action custom IDs must be unique within a message.');
        }

        foreach (array_chunk($buttons, 5) as $row) {
            $components[] = [
                'type' => 1,
                'components' => $row,
            ];
        }

        if ($components === []) {
            throw new RuntimeException('A Discord card must contain visible content or actions.');
        }

        self::validateContent($card, $components);

        return [
            'flags' => self::FLAG,
            'components' => [[
                'type' => 17,
                'accent_color' => 0x5865F2,
                'components' => $components,
            ]],
        ];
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

    /** @param array<int, array<string, mixed>> $components */
    protected static function validateContent(Card $card, array $components): void
    {
        $length = collect($components)->sum(fn (array $component): int => Str::length((string) ($component['content'] ?? '')));
        $count = 1 + collect($components)->sum(fn (array $component): int => 1 + count((array) ($component['components'] ?? [])) + count((array) ($component['items'] ?? [])));

        if (Str::length($card->title ?? '') > 256 || Str::length($card->imageUrl ?? '') > 2048 || $length > 4000 || $count > 40) {
            throw new RuntimeException('Discord card content exceeds a Components V2 limit.');
        }

        foreach ($card->fields as $label => $value) {
            if (Str::length($label) > 256 || Str::length($value) > 1024) {
                throw new RuntimeException("Discord card field [{$label}] exceeds a Components V2 limit.");
            }
        }
    }
}
