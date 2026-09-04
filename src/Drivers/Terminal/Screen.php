<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Terminal;

class Screen
{
    public static function header(string $bot, string $meta, string $hint, int $width): string
    {
        return static::turn(
            $bot,
            'text-cyan',
            Html::block(Html::escape($meta), 'text-gray').Html::block(Html::escape($hint), 'text-gray'),
            $width,
        );
    }

    public static function turn(string $label, string $classes, string $body, int $width): string
    {
        return Html::gap().'<div class="flex mx-2 w-'.$width.'">'
            .'<span class="font-bold '.$classes.'">'.Html::escape($label).'</span>'
            .Html::rule()
            .'</div>'
            .$body;
    }

    public static function status(string $label): string
    {
        return Html::block(
            '<span class="text-yellow">⋮</span><span class="ml-1 text-gray">'.Html::escape($label).'</span>',
            'flex',
        );
    }
}
