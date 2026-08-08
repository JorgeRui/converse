<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;

class ModalSubmission implements BotEvent
{
    use InteractsWithThread;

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
        public ?string $viewId = null,
        public ?string $id = null,
        public array $raw = [],
    ) {}

    public function user(): ?Authenticatable
    {
        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->threadId->connection);
    }
}
