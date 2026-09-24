<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\CardRenderer;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * @implements CardRenderer<string>
 * @implements ActionRenderer<array<int, array<int, array<string, string>>>>
 */
class KeyboardRenderer implements ActionRenderer, CardRenderer
{
    protected const string PLACEHOLDER = "\x1D";

    /** @var array<int, array<int, array<string, string>>> */
    protected array $buttons = [];

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card->validate();

        $raw = $card->raw();

        if (array_key_exists('telegram', $raw)) {
            return $raw['telegram'];
        }

        return new static()->payload(Container::getInstance()->make(CallbackRegistry::class)->register($card));
    }

    /** @return array<string, mixed> */
    protected function payload(Card $card): array
    {
        $html = $this->html($card);

        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($visible === '' || Str::length($visible) > 4096) {
            throw new InvalidCardException('Telegram card text must contain between 1 and 4096 characters.');
        }

        return ['text' => $html, 'parse_mode' => 'HTML', ...$this->keyboard()];
    }

    protected function html(Card $card): string
    {
        $this->buttons = [];

        $html = $this->join(collect([
            $card->title() === null ? '' : $this->heading($card->title()),
            $card->subtitle() === null ? '' : $this->caption($card->subtitle()),
        ])->concat($card->children()->map(fn (CardElement $child): string => $child->renderWith($this))));

        return $html === '' ? static::escape($card->fallbackText()) : $html;
    }

    /** @return array{reply_markup?: array{inline_keyboard: array<int, array<int, array<string, string>>>}} */
    protected function keyboard(): array
    {
        return $this->buttons === [] ? [] : ['reply_markup' => ['inline_keyboard' => $this->buttons]];
    }

    /** @param  Collection<int, string>  $parts */
    protected function join(Collection $parts): string
    {
        return $parts->filter(fn (string $part): bool => $part !== '')->implode($this->separator());
    }

    protected function separator(): string
    {
        return "\n\n";
    }

    protected function heading(string $title): string
    {
        return '<b>'.static::escape($title).'</b>';
    }

    protected function caption(string $subtitle): string
    {
        return '<i>'.static::escape($subtitle).'</i>';
    }

    public function renderText(Text $text): string
    {
        return static::format($text->text());
    }

    public function renderImage(Image $image): string
    {
        return static::escape($image->fallbackText());
    }

    public function renderDivider(Divider $divider): string
    {
        return '———';
    }

    public function renderLink(CardLink $link): string
    {
        return '<a href="'.static::escape($link->url()).'">'.static::escape($link->label()).'</a>';
    }

    public function renderFields(Fields $fields): string
    {
        return $fields->children()->map(fn (Field $field): string => '<b>'.static::escape($field->label())."</b>\n".static::format($field->value()))->implode("\n\n");
    }

    public function renderTable(Table $table): string
    {
        return '<pre>'.static::escape($table->fallbackText()).'</pre>';
    }

    public function renderSection(Section $section): string
    {
        return $this->join($section->children()->map(fn (CardElement $child): string => $child->renderWith($this)));
    }

    public function renderActions(Actions $actions): string
    {
        array_push($this->buttons, ...$actions->children()->flatMap(fn (ActionElement $action): array => $action->renderWith($this)));

        return '';
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function renderButton(Button $button): array
    {
        return [[['text' => $button->label(), ...($button->url() === null ? ['callback_data' => static::callback($button->id(), $button->value())] : ['url' => $button->url()])]]];
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function renderLinkButton(LinkButton $button): array
    {
        return [[['text' => $button->label(), 'url' => $button->url()]]];
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function renderSelect(Select $select): array
    {
        return $select->options()->map(fn (Option $option): array => [['text' => $option->label(), 'callback_data' => static::callback($select->id(), $option->value())]])->all();
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->renderSelect($select);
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
