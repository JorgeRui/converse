<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Illuminate\Support\Str;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use RuntimeException;

class KeyboardRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        $card->validate();

        if (isset($card->raw['telegram'])) {
            return $card->raw['telegram'];
        }

        $heading = collect([
            $card->title === null ? null : '<b>'.self::escape($card->title).'</b>',
            $card->subtitle === null ? null : '<i>'.self::escape($card->subtitle).'</i>',
        ])->filter(fn (?string $value): bool => $value !== null)->implode("\n");
        $body = $card->text === null ? null : self::format($card->text);

        $fields = collect($card->fields)
            ->map(fn (string $value, string $label): string => '<b>'.self::escape($label)."</b>\n".self::format($value))
            ->values();

        $text = collect([$heading === '' ? null : $heading, $body])
            ->merge($fields)
            ->filter(fn (?string $value): bool => $value !== null)
            ->implode("\n\n");

        if ($text === '') {
            $text = self::escape($card->fallbackText());
        }

        $visibleText = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($visibleText === '' || Str::length($visibleText) > 4096) {
            throw new RuntimeException('Telegram card text must contain between 1 and 4096 characters.');
        }

        $params = ['text' => $text, 'parse_mode' => 'HTML'];

        $keyboard = self::keyboard($card);

        if ($keyboard !== null) {
            $params['reply_markup'] = $keyboard;
        }

        return $params;
    }

    /**
     * @return array<string, mixed>
     */
    public static function renderRich(Card $card): array
    {
        $card->validate();

        if (isset($card->raw['telegram'])) {
            return $card->raw['telegram'];
        }

        $html = collect([
            $card->title === null ? null : '<h1>'.self::escape($card->title).'</h1>',
            $card->subtitle === null ? null : '<footer>'.self::escape($card->subtitle).'</footer>',
            $card->imageUrl === null ? null : '<figure><img src="'.self::escape($card->imageUrl).'"/>'.($card->imageAlt === null ? '' : '<figcaption>'.self::escape($card->imageAlt).'</figcaption>').'</figure>',
            $card->text === null ? null : '<p>'.self::format($card->text).'</p>',
            $card->fields === [] ? null : '<table bordered>'.collect($card->fields)
                ->map(fn (string $value, string $label): string => '<tr><th>'.self::escape($label).'</th><td>'.self::format($value).'</td></tr>')
                ->implode('').'</table>',
            $card->divider ? '<hr/>' : null,
        ])->filter(fn (?string $value): bool => $value !== null)->implode('');

        if ($html === '') {
            $html = '<p>'.self::escape($card->fallbackText()).'</p>';
        }

        $rich = ['rich_message' => ['html' => $html]];
        $keyboard = self::keyboard($card);

        if ($keyboard !== null) {
            $rich['reply_markup'] = $keyboard;
        }

        return $rich;
    }

    /** @return array{inline_keyboard: array<int, array<int, array<string, string>>>}|null */
    protected static function keyboard(Card $card): ?array
    {
        if ($card->actions === []) {
            return null;
        }

        return ['inline_keyboard' => array_map(
            fn (array $row): array => array_map(self::button(...), $row),
            array_chunk($card->actions, 2),
        )];
    }

    /** @return array<string, string> */
    protected static function button(Button $button): array
    {
        $callback = $button->value === null ? $button->id : "{$button->id}|{$button->value}";

        if ($button->url === null && strlen($callback) > 64) {
            throw new RuntimeException("Telegram card action [{$button->id}] exceeds the 64 bytes callback data limit.");
        }

        if (Str::length($button->label) > 64) {
            throw new RuntimeException("Telegram card action [{$button->id}] exceeds the 64 character label limit.");
        }

        if ($button->url !== null) {
            return ['text' => $button->label, 'url' => $button->url];
        }

        return [
            'text' => $button->label,
            'callback_data' => $callback,
        ];
    }

    protected static function format(string $text): string
    {
        $code = [];
        $text = preg_replace_callback('/`([^`\n]*)`/', function (array $match) use (&$code): string {
            $token = "\x1D".count($code)."\x1D";
            $code[$token] = '<code>'.self::escape($match[1]).'</code>';

            return $token;
        }, $text) ?? $text;
        $text = self::escape($text);
        $text = self::tag($text, '/\*\*(.+?)\*\*/s', 'b');
        $text = self::tag($text, '/~~(.+?)~~/s', 's');
        $text = self::tag($text, '/(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/s', 'i');

        return strtr($text, $code);
    }

    protected static function tag(string $text, string $pattern, string $tag): string
    {
        return preg_replace_callback($pattern, function (array $match) use ($tag): string {
            $parts = preg_split('/(\x1D\d+\x1D)/', $match[1], flags: PREG_SPLIT_DELIM_CAPTURE);

            return collect($parts === false ? [$match[1]] : $parts)
                ->map(fn (string $part): string => preg_match('/^\x1D\d+\x1D$/', $part) === 1 || $part === '' ? $part : "<{$tag}>{$part}</{$tag}>")
                ->implode('');
        }, $text) ?? $text;
    }

    protected static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
