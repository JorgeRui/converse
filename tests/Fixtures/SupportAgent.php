<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Promptable;

class SupportAgent implements Agent, Conversational
{
    use Promptable;

    public static int $instances = 0;

    public function __construct()
    {
        static::$instances++;
    }

    public function instructions(): string
    {
        return 'Help the user.';
    }

    public function messages(): iterable
    {
        return [];
    }
}
