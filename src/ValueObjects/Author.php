<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use JsonSerializable;

/** @implements Arrayable<string, mixed> */
class Author implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $username = null,
        public bool $isBot = false,
        public array $raw = [],
        public ?string $email = null,
        public bool $isCurrentBot = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'is_bot' => $this->isBot,
            'is_current_bot' => $this->isCurrentBot,
            'raw' => $this->raw,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStoredArray(array $data): self
    {
        $raw = Arr::get($data, 'raw');

        return new self(
            id: (string) Arr::get($data, 'id', ''),
            name: Arr::get($data, 'name'),
            username: Arr::get($data, 'username'),
            isBot: (bool) Arr::get($data, 'is_bot', false),
            raw: is_array($raw) ? $raw : [],
            email: Arr::get($data, 'email'),
            isCurrentBot: (bool) Arr::get($data, 'is_current_bot', false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toContext(): string
    {
        return implode("\n", [
            'sender_type: '.$this->senderType(),
            ...($this->id !== '' ? ['sender_id: '.$this->singleLine($this->id)] : []),
            ...($this->name !== null ? ['sender_name: '.$this->singleLine($this->name)] : []),
            ...($this->username !== null ? ['sender_username: '.$this->singleLine($this->username)] : []),
        ]);
    }

    protected function singleLine(string $value): string
    {
        return (string) preg_replace(
            ['~\R~', '~<(?=\s*/?\s*(?:message|content))~i'],
            [' ', '<\\\\'],
            $value,
        );
    }

    protected function senderType(): string
    {
        return match (true) {
            $this->isCurrentBot => 'agent',
            $this->isBot => 'bot',
            $this->id === '' => 'unknown',
            default => 'user',
        };
    }
}
