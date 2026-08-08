<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Support\Str;

enum Emoji: string
{
    case ThumbsUp = '👍';
    case ThumbsDown = '👎';
    case Heart = '❤';
    case Smile = '😊';
    case Laugh = '😂';
    case Thinking = '🤔';
    case Eyes = '👀';
    case Fire = '🔥';
    case Check = '✅';
    case Cross = '❌';
    case Question = '❓';
    case Party = '🎉';
    case Rocket = '🚀';
    case Star = '⭐';
    case Wave = '👋';
    case Clap = '👏';
    case Hundred = '💯';
    case Warning = '⚠';
    case RaisedHands = '🙌';
    case Muscle = '💪';
    case OkHand = '👌';
    case Sad = '😢';
    case Memo = '📝';
    case Gear = '⚙';
    case Wrench = '🔧';
    case Bug = '🐛';
    case Calendar = '📅';
    case Clock = '🕐';
    case Sun = '☀';
    case Rainbow = '🌈';

    /**
     * @return array<int, string>
     */
    public function shortcodes(): array
    {
        return match ($this) {
            self::ThumbsUp => ['thumbsup', '+1', 'thumbs_up'],
            self::ThumbsDown => ['thumbsdown', '-1', 'thumbs_down'],
            self::Heart => ['heart'],
            self::Smile => ['blush', 'smile'],
            self::Laugh => ['joy', 'laugh'],
            self::Thinking => ['thinking_face', 'thinking'],
            self::Eyes => ['eyes'],
            self::Fire => ['fire'],
            self::Check => ['white_check_mark', 'check'],
            self::Cross => ['x'],
            self::Question => ['question'],
            self::Party => ['tada', 'party'],
            self::Rocket => ['rocket'],
            self::Star => ['star'],
            self::Wave => ['wave'],
            self::Clap => ['clap'],
            self::Hundred => ['100', 'hundred'],
            self::Warning => ['warning'],
            self::RaisedHands => ['raised_hands'],
            self::Muscle => ['muscle'],
            self::OkHand => ['ok_hand'],
            self::Sad => ['cry', 'sad'],
            self::Memo => ['memo'],
            self::Gear => ['gear'],
            self::Wrench => ['wrench'],
            self::Bug => ['bug'],
            self::Calendar => ['date', 'calendar'],
            self::Clock => ['clock1', 'clock'],
            self::Sun => ['sunny', 'sun'],
            self::Rainbow => ['rainbow'],
        };
    }

    public static function parse(self|string $emoji): ?self
    {
        if ($emoji instanceof self) {
            return $emoji;
        }

        $emoji = self::clean($emoji);

        return self::tryFrom($emoji) ?? array_find(
            self::cases(),
            fn (self $case): bool => in_array($emoji, $case->shortcodes(), true),
        );
    }

    public static function unicode(self|string $emoji): string
    {
        return $emoji instanceof self
            ? $emoji->value
            : self::parse($emoji)->value ?? self::custom($emoji)['unicode'] ?? self::clean($emoji);
    }

    public static function shortcode(self|string $emoji): string
    {
        return $emoji instanceof self
            ? $emoji->shortcodes()[0]
            : self::parse($emoji)?->shortcodes()[0] ?? self::custom($emoji)['slack'] ?? self::clean($emoji);
    }

    /**
     * @param  array<string, array{slack?: string, unicode?: string}>  $emoji
     */
    public static function register(array $emoji): void
    {
        config()->set('converse.emoji', array_merge(self::registered(), $emoji));
    }

    /**
     * @return array<string, array{slack?: string, unicode?: string}>
     */
    protected static function registered(): array
    {
        return (array) config('converse.emoji', []);
    }

    /**
     * @return array{slack: string, unicode: string}|null
     */
    protected static function custom(string $emoji): ?array
    {
        $emoji = self::clean($emoji);

        foreach (self::registered() as $name => $formats) {
            $formats = [
                'slack' => $formats['slack'] ?? (string) $name,
                'unicode' => $formats['unicode'] ?? (string) $name,
            ];

            if (in_array($emoji, [(string) $name, $formats['slack'], $formats['unicode']], true)) {
                return $formats;
            }
        }

        return null;
    }

    protected static function clean(string $emoji): string
    {
        return Str::of($emoji)->trim()->trim(':')->replace("\u{FE0F}", '')->value();
    }
}
