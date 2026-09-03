<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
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
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

class KeyboardRenderer
{
    protected const string PLACEHOLDER = "\x1D";

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        return static::renderCard($card, false);
    }

    /** @return array<string, mixed> */
    public static function renderRich(Card $card): array
    {
        return static::renderCard($card, true);
    }

    /** @return array<string, mixed> */
    protected static function renderCard(Card $card, bool $rich): array
    {
        $card->validate();

        $raw = $card->raw();

        if (array_key_exists('telegram', $raw)) {
            return $raw['telegram'];
        }

        $card = Container::getInstance()->make(CallbackRegistry::class)->register($card);

        $parts = [];

        if ($card->title() !== null) {
            $parts[] = $rich ? '<h1>'.static::escape($card->title()).'</h1>' : '<b>'.static::escape($card->title()).'</b>';
        }

        if ($card->subtitle() !== null) {
            $parts[] = $rich ? '<footer>'.static::escape($card->subtitle()).'</footer>' : '<i>'.static::escape($card->subtitle()).'</i>';
        }

        $parts = [...$parts, ...$card->children()->map(fn (CardElement $child): string => static::element($child, $rich))->filter(fn (string $part): bool => $part !== '')];

        $html = implode($rich ? '' : "\n\n", $parts);

        if ($html === '') {
            $html = static::escape($card->fallbackText());
        }

        $keyboard = static::keyboard($card->children());

        if ($rich) {
            return ['rich_message' => ['html' => $html], ...($keyboard === null ? [] : ['reply_markup' => $keyboard])];
        }

        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($visible === '' || Str::length($visible) > 4096) {
            throw new InvalidCardException('Telegram card text must contain between 1 and 4096 characters.');
        }

        return ['text' => $html, 'parse_mode' => 'HTML', ...($keyboard === null ? [] : ['reply_markup' => $keyboard])];
    }

    protected static function element(CardElement $element, bool $rich): string
    {
        if ($element instanceof Text) {
            return $rich ? '<p>'.static::format($element->text()).'</p>' : static::format($element->text());
        }

        if ($element instanceof Image) {
            return $rich ? '<figure><img src="'.static::escape($element->url()).'"/>'.($element->alt() === null ? '' : '<figcaption>'.static::escape($element->alt()).'</figcaption>').'</figure>' : static::escape($element->fallbackText());
        }

        if ($element instanceof Divider) {
            return $rich ? '<hr/>' : '———';
        }

        if ($element instanceof CardLink) {
            return '<a href="'.static::escape($element->url()).'">'.static::escape($element->label()).'</a>';
        }

        if ($element instanceof Fields) {
            if ($rich) {
                return '<table bordered>'.$element->children()->map(fn (Field $field): string => '<tr><th>'.static::escape($field->label()).'</th><td>'.static::format($field->value()).'</td></tr>')->implode('').'</table>';
            }

            return $element->children()->map(fn (Field $field): string => '<b>'.static::escape($field->label())."</b>\n".static::format($field->value()))->implode("\n\n");
        }

        if ($element instanceof Table) {
            if ($rich) {
                return '<table bordered>'.$element->rows()
                    ->prepend($element->headers())
                    ->map(fn (array $row, int $index): string => '<tr>'.implode('', array_map(fn (string $cell): string => ($index === 0 ? '<th>' : '<td>').static::escape($cell).($index === 0 ? '</th>' : '</td>'), $row)).'</tr>')
                    ->implode('').'</table>';
            }

            return '<pre>'.static::escape($element->fallbackText()).'</pre>';
        }

        if ($element instanceof Section) {
            return $element->children()->map(fn (CardElement $child): string => static::element($child, $rich))->filter(fn (string $part): bool => $part !== '')->implode($rich ? '' : "\n\n");
        }

        return '';
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return array{inline_keyboard: array<int, array<int, array<string, string>>>}|null
     */
    protected static function keyboard(Collection $elements): ?array
    {
        $buttons = [];

        foreach ($elements as $element) {
            if ($element instanceof Section) {
                $nested = static::keyboard($element->children());
                array_push($buttons, ...($nested['inline_keyboard'] ?? []));
            }

            if (! $element instanceof Actions) {
                continue;
            }

            foreach ($element->children() as $action) {
                if ($action instanceof Select) {
                    foreach ($action->options() as $option) {
                        $buttons[] = [['text' => $option->label(), 'callback_data' => static::callback($action->id(), $option->value())]];
                    }
                } elseif ($action instanceof LinkButton) {
                    $buttons[] = [['text' => $action->label(), 'url' => $action->url()]];
                } elseif ($action instanceof Button) {
                    $buttons[] = [['text' => $action->label(), ...($action->url() === null ? ['callback_data' => static::callback($action->id(), $action->value())] : ['url' => $action->url()])]];
                }
            }
        }

        return $buttons === [] ? null : ['inline_keyboard' => $buttons];
    }

    protected static function callback(string $id, ?string $value): string
    {
        $callback = $id.($value === null ? '' : '|'.$value);

        if (strlen($callback) > 64) {
            throw new InvalidCardException("Telegram card action [{$id}] exceeds the 64 byte callback data limit.");
        }

        return $callback;
    }

    protected static function format(string $text): string
    {
        $text = str_replace(static::PLACEHOLDER, '', $text);
        $code = [];
        $text = preg_replace_callback('/`([^`\n]*)`/', function (array $match) use (&$code): string {
            $token = static::PLACEHOLDER.count($code).static::PLACEHOLDER;
            $code[$token] = '<code>'.static::escape($match[1]).'</code>';

            return $token;
        }, $text) ?? $text;

        $text = static::escape($text);
        $text = preg_replace(['/\*\*(.+?)\*\*/s', '/~~(.+?)~~/s', '/(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/s'], ['<b>$1</b>', '<s>$1</s>', '<i>$1</i>'], $text) ?? $text;

        return strtr($text, $code);
    }

    protected static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
