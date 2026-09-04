<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Laravel\Converse\Actions\CreateReactionAction;
use Laravel\Converse\Actions\DeleteMessageAction;
use Laravel\Converse\Actions\DeleteReactionAction;
use Laravel\Converse\Actions\UpdateMessageAction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;

/** @implements Arrayable<string, mixed> */
class SentMessage implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        protected Thread $thread,
        protected string $id,
        protected array $raw = [],
    ) {}

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    public function edit(Card|Markdown|string $content): SentMessage
    {
        return Container::getInstance()->make(UpdateMessageAction::class)->handle($this->thread, $this, $content);
    }

    public function delete(): void
    {
        Container::getInstance()->make(DeleteMessageAction::class)->handle($this->thread, $this);
    }

    public function react(Emoji|string $emoji): void
    {
        Container::getInstance()->make(CreateReactionAction::class)->handle($this->thread, $this, $emoji);
    }

    public function removeReaction(Emoji|string $emoji): void
    {
        Container::getInstance()->make(DeleteReactionAction::class)->handle($this->thread, $this, $emoji);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'thread_id' => $this->thread->toArray(),
            'id' => $this->id,
            'raw' => $this->raw,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
