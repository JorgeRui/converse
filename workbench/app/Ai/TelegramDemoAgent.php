<?php

declare(strict_types=1);

namespace Workbench\App\Ai;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

class TelegramDemoAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are the Laravel Converse Telegram demo assistant. Answer concisely and helpfully. Explain that /ping and /card are available to demonstrate explicit bot handlers.';
    }
}
