<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Illuminate\Support\Str;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use RuntimeException;

class BlockKitRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        $card->validate();

        if (isset($card->raw['slack'])) {
            return $card->raw['slack'] + ['text' => $card->fallbackText()];
        }

        self::validateContent($card);

        $blocks = [];
        $content = [];

        if ($card->title !== null) {
            $blocks[] = ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $card->title, 'emoji' => true]];
        }

        if ($card->subtitle !== null) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => self::mrkdwn($card->subtitle)]]];
        }

        if ($card->imageUrl !== null) {
            $content[] = [
                'type' => 'image',
                'image_url' => $card->imageUrl,
                'alt_text' => $card->imageAlt ?? $card->title ?? 'Card image',
            ];
        }

        if ($card->text !== null) {
            $content[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => self::mrkdwn($card->text)]];
        }

        foreach (array_chunk($card->fields, 10, true) as $fields) {
            $content[] = [
                'type' => 'section',
                'fields' => collect($fields)
                    ->map(fn (string $value, string $label): array => ['type' => 'mrkdwn', 'text' => '*'.self::mrkdwn($label)."*\n".self::mrkdwn($value)])
                    ->values()
                    ->all(),
            ];
        }

        if ($card->divider && ($blocks !== [] || $content !== [])) {
            $content[] = ['type' => 'divider'];
        }

        if ($card->actions !== []) {
            $content[] = [
                'type' => 'actions',
                'elements' => collect($card->actions)
                    ->map(self::button(...))
                    ->all(),
            ];
        }

        if ($card->title !== null && $content !== [] && Str::length(self::mrkdwn($card->subtitle ?? '')) <= 150) {
            $blocks = [[
                'type' => 'container',
                'title' => ['type' => 'plain_text', 'text' => $card->title, 'emoji' => true],
                ...($card->subtitle === null ? [] : ['subtitle' => ['type' => 'mrkdwn', 'text' => self::mrkdwn($card->subtitle)]]),
                'child_blocks' => $content,
            ]];
        } else {
            array_push($blocks, ...$content);
        }

        if ($blocks === [] && $card->fallbackText() === '') {
            throw new RuntimeException('A Slack card must contain visible content or actions.');
        }

        return ['blocks' => $blocks, 'text' => $card->fallbackText()];
    }

    /** @return array<string, mixed> */
    protected static function button(Button $button): array
    {
        if (Str::length($button->id) > 255 || Str::length($button->label) > 75 || Str::length($button->value ?? '') > 2000 || Str::length($button->url ?? '') > 3000) {
            throw new RuntimeException("Slack card action [{$button->id}] exceeds a Block Kit limit.");
        }

        $payload = [
            'type' => 'button',
            'action_id' => $button->id,
            'text' => ['type' => 'plain_text', 'text' => $button->label, 'emoji' => true],
        ];

        if ($button->url !== null) {
            $payload['url'] = $button->url;
        }

        if ($button->value !== null) {
            $payload['value'] = $button->value;
        }

        if ($button->style !== 'default') {
            $payload['style'] = $button->style;
        }

        return $payload;
    }

    protected static function mrkdwn(string $text): string
    {
        $code = [];
        $text = preg_replace_callback('/`[^`\n]*`/', function (array $match) use (&$code): string {
            $token = "\x1D".count($code)."\x1D";
            $code[$token] = $match[0];

            return $token;
        }, $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $text) ?? $text;
        $text = preg_replace('/~~(.+?)~~/s', '~$1~', $text) ?? $text;

        return strtr($text, $code);
    }

    protected static function validateContent(Card $card): void
    {
        if (Str::length($card->title ?? '') > 150
            || Str::length(self::mrkdwn($card->subtitle ?? '')) > 3000
            || Str::length(self::mrkdwn($card->text ?? '')) > 3000
            || Str::length($card->imageUrl ?? '') > 3000
            || Str::length($card->imageAlt ?? '') > 2000
            || Str::length($card->fallbackText()) > 4000) {
            throw new RuntimeException('Slack card content exceeds a Block Kit limit.');
        }

        foreach ($card->fields as $label => $value) {
            if (Str::length('*'.self::mrkdwn($label)."*\n".self::mrkdwn($value)) > 2000) {
                throw new RuntimeException("Slack card field [{$label}] exceeds the 2000 character limit.");
            }
        }
    }
}
