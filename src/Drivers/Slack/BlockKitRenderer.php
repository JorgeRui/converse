<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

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
 * @implements CardRenderer<array<int, array<string, mixed>>>
 * @implements ActionRenderer<array<string, mixed>>
 */
class BlockKitRenderer implements ActionRenderer, CardRenderer
{
    public const string LINK_ACTION_PREFIX = 'link_';

    protected const string PLACEHOLDER = "\x1D";

    protected const string MENTION = '/<[@#][A-Z0-9]+(?:\|[^<>|]*)?>/';

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card->validate();

        $fallback = static::escape($card->fallbackText());
        $raw = $card->raw();

        if (array_key_exists('slack', $raw)) {
            return $raw['slack'] + ['text' => $fallback];
        }

        $card = Container::getInstance()->make(CallbackRegistry::class)->register($card);

        if (Str::length($card->title() ?? '') > 150 || Str::length(static::mrkdwn($card->subtitle() ?? '')) > 3000 || Str::length($fallback) > 4000) {
            throw new InvalidCardException('Slack card content exceeds a Block Kit limit.');
        }

        $blocks = [];

        if ($card->title() !== null) {
            $blocks[] = preg_match(static::MENTION, $card->title()) === 1
                ? ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*'.static::mrkdwn($card->title()).'*']]
                : ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $card->title(), 'emoji' => true]];
        }

        if ($card->subtitle() !== null) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => static::mrkdwn($card->subtitle())]]];
        }

        $blocks = [...$blocks, ...new static()->blocks($card->children())];

        if ($blocks === [] && $card->fallbackText() === '') {
            throw new InvalidCardException('A Slack card must contain visible content or actions.');
        }

        return ['blocks' => $blocks, 'text' => $fallback];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderText(Text $text): array
    {
        $mrkdwn = static::mrkdwn($text->text(), $text->isRaw());

        if (Str::length($mrkdwn) > 3000) {
            throw new InvalidCardException('Slack card text exceeds the 3000 character limit.');
        }

        return [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $mrkdwn]]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderImage(Image $image): array
    {
        return [['type' => 'image', 'image_url' => $image->url(), 'alt_text' => $image->alt() ?? 'Card image']];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderDivider(Divider $divider): array
    {
        return [['type' => 'divider']];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderLink(CardLink $link): array
    {
        return [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => static::link($link->url(), static::mrkdwn($link->label()))]]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderFields(Fields $fields): array
    {
        return $fields->children()
            ->chunk(10)
            ->map(fn (Collection $chunk): array => [
                'type' => 'section',
                'fields' => $chunk->map(fn (Field $field): array => ['type' => 'mrkdwn', 'text' => '*'.static::mrkdwn($field->label())."*\n".static::mrkdwn($field->value())])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function renderTable(Table $table): array
    {
        $rows = $table->rows()
            ->prepend($table->headers())
            ->map(fn (array $row): array => array_map(fn (string $value): array => ['type' => 'raw_text', 'text' => $value], $row))
            ->all();

        return [
            ...($table->caption() === null ? [] : [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*'.static::mrkdwn($table->caption()).'*']]]),
            ['type' => 'table', 'rows' => $rows],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderSection(Section $section): array
    {
        return $this->blocks($section->children());
    }

    /** @return array<int, array<string, mixed>> */
    public function renderActions(Actions $actions): array
    {
        return [['type' => 'actions', 'elements' => $actions->children()->map(fn (ActionElement $action): array => $action->renderWith($this))->all()]];
    }

    /** @return array<string, mixed> */
    public function renderButton(Button $button): array
    {
        return [
            'type' => 'button',
            'action_id' => $button->id(),
            'text' => ['type' => 'plain_text', 'text' => $button->label(), 'emoji' => true],
            ...($button->url() === null ? [] : ['url' => $button->url()]),
            ...($button->value() === null ? [] : ['value' => $button->value()]),
            ...($button->style() === 'default' ? [] : ['style' => $button->style()]),
        ];
    }

    /** @return array<string, mixed> */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['type' => 'button', 'action_id' => static::LINK_ACTION_PREFIX.substr(hash('sha256', $button->url()), 0, 24), 'text' => ['type' => 'plain_text', 'text' => $button->label(), 'emoji' => true], 'url' => $button->url()];
    }

    /** @return array<string, mixed> */
    public function renderSelect(Select $select): array
    {
        return [
            'type' => 'static_select',
            'action_id' => $select->id(),
            ...($select->placeholder() === null ? [] : ['placeholder' => ['type' => 'plain_text', 'text' => $select->placeholder(), 'emoji' => true]]),
            'options' => $this->options($select),
        ];
    }

    /** @return array<string, mixed> */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return ['type' => 'radio_buttons', 'action_id' => $select->id(), 'options' => $this->options($select)];
    }

    /** @return array<int, array<string, mixed>> */
    protected function options(Select $select): array
    {
        return $select->options()->map(fn (Option $option): array => [
            'text' => ['type' => 'plain_text', 'text' => $option->label(), 'emoji' => true],
            'value' => $option->value(),
            ...($option->description() === null ? [] : ['description' => ['type' => 'plain_text', 'text' => $option->description(), 'emoji' => true]]),
        ])->all();
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return array<int, array<string, mixed>>
     */
    protected function blocks(Collection $elements): array
    {
        return $elements->flatMap(fn (CardElement $element): array => $element->renderWith($this))->values()->all();
    }

    protected static function link(string $url, string $label): string
    {
        return '<'.strtr($url, ['<' => '%3C', '>' => '%3E', '|' => '%7C']).'|'.strtr($label, ['<' => '&lt;', '>' => '&gt;']).'>';
    }

    public static function escape(string $text): string
    {
        $mentions = [];
        $keep = function (array $match) use (&$mentions): string {
            $key = static::PLACEHOLDER.'@'.count($mentions).static::PLACEHOLDER;
            $mentions[$key] = $match[0];

            return $key;
        };

        $text = preg_replace_callback(static::MENTION, $keep, str_replace(static::PLACEHOLDER, '', $text)) ?? $text;

        return strtr(strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']), $mentions);
    }

    protected static function mrkdwn(string $text, bool $raw = false): string
    {
        $text = str_replace(static::PLACEHOLDER, '', $raw ? $text : static::escape($text));
        $code = [];
        $token = function (array $match) use (&$code): string {
            $key = static::PLACEHOLDER.count($code).static::PLACEHOLDER;
            $code[$key] = $match[0];

            return $key;
        };

        $text = preg_replace_callback('/```.*?(?:```|$)/s', $token, $text) ?? $text;
        $text = preg_replace_callback('/`[^`\n]*`/', $token, $text) ?? $text;

        return strtr(preg_replace(['/\*\*(.+?)\*\*/s', '/~~(.+?)~~/s'], ['*$1*', '~$1~'], $text) ?? $text, $code);
    }
}
