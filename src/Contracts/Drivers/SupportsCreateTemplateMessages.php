<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsCreateTemplateMessages extends Driver
{
    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplate(ThreadId $threadId, string $name, string $language, array $components = []): SentMessage;
}
