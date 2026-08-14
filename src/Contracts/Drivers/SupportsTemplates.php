<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface SupportsTemplates extends Driver
{
    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplate(ThreadId $threadId, string $name, string $language, array $components = []): SentMessage;
}
