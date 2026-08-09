<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Laravel\Converse\Concerns\InteractsWithRelatedMessage;
use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Concerns\ResolvesUser;
use Laravel\Converse\Contracts\BotEvent;

class ModalSubmission implements BotEvent
{
    use InteractsWithRelatedMessage;
    use InteractsWithThread;
    use ResolvesUser;

    /**
     * @param  array<string, string>  $values
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $modalId,
        public Author $author,
        public array $values,
        public ?string $metadata = null,
        public ?string $messageId = null,
        public ?string $viewId = null,
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
