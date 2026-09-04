<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Cards\ActionElement;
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
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

class BlockKitRenderer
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

        $blocks = [...$blocks, ...$card->children()->flatMap(static::element(...))];

        if ($blocks === [] && $card->fallbackText() === '') {
            throw new InvalidCardException('A Slack card must contain visible content or actions.');
        }

        return ['blocks' => $blocks, 'text' => $fallback];
    }

    /** @return array<int, array<string, mixed>> */
    protected static function element(CardElement $element): array
    {
        if ($element instanceof Text) {
            $text = static::mrkdwn($element->text(), $element->isRaw());

            if (Str::length($text) > 3000) {
                throw new InvalidCardException('Slack card text exceeds the 3000 character limit.');
            }

            return [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]]];
        }

        if ($element instanceof Image) {
            return [['type' => 'image', 'image_url' => $element->url(), 'alt_text' => $element->alt() ?? 'Card image']];
        }

        if ($element instanceof Divider) {
            return [['type' => 'divider']];
        }

        if ($element instanceof CardLink) {
            return [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => static::link($element->url(), static::mrkdwn($element->label()))]]];
        }

        if ($element instanceof Fields) {
            return $element->children()
                ->chunk(10)
                ->map(fn (Collection $fields): array => [
                    'type' => 'section',
                    'fields' => $fields->map(fn (Field $field): array => ['type' => 'mrkdwn', 'text' => '*'.static::mrkdwn($field->label())."*\n".static::mrkdwn($field->value())])->values()->all(),
                ])
                ->values()
                ->all();
        }

        if ($element instanceof Section) {
            return $element->children()->flatMap(static::element(...))->all();
        }

        if ($element instanceof Actions) {
            return [['type' => 'actions', 'elements' => $element->children()->map(static::action(...))->all()]];
        }

        if ($element instanceof Table) {
            $rows = $element->rows()
                ->prepend($element->headers())
                ->map(fn (array $row): array => array_map(fn (string $value): array => ['type' => 'raw_text', 'text' => $value], $row))
                ->all();

            return [
                ...($element->caption() === null ? [] : [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*'.static::mrkdwn($element->caption()).'*']]]),
                ['type' => 'table', 'rows' => $rows],
            ];
        }

        return [];
    }

    /** @return array<string, mixed> */
    protected static function action(ActionElement $action): array
    {
        if ($action instanceof LinkButton) {
            return ['type' => 'button', 'action_id' => static::LINK_ACTION_PREFIX.substr(hash('sha256', $action->url()), 0, 24), 'text' => ['type' => 'plain_text', 'text' => $action->label(), 'emoji' => true], 'url' => $action->url()];
        }

        if ($action instanceof Select) {
            return [
                'type' => $action instanceof RadioSelect ? 'radio_buttons' : 'static_select',
                'action_id' => $action->id(),
                ...($action->placeholder() === null || $action instanceof RadioSelect ? [] : ['placeholder' => ['type' => 'plain_text', 'text' => $action->placeholder(), 'emoji' => true]]),
                'options' => $action->options()->map(fn (Option $option): array => [
                    'text' => ['type' => 'plain_text', 'text' => $option->label(), 'emoji' => true],
                    'value' => $option->value(),
                    ...($option->description() === null ? [] : ['description' => ['type' => 'plain_text', 'text' => $option->description(), 'emoji' => true]]),
                ])->all(),
            ];
        }

        if (! $action instanceof Button) {
            return [];
        }

        return [
            'type' => 'button',
            'action_id' => $action->id(),
            'text' => ['type' => 'plain_text', 'text' => $action->label(), 'emoji' => true],
            ...($action->url() === null ? [] : ['url' => $action->url()]),
            ...($action->value() === null ? [] : ['value' => $action->value()]),
            ...($action->style() === 'default' ? [] : ['style' => $action->style()]),
        ];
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
