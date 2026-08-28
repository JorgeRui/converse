<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use JsonSerializable;

/** @implements Arrayable<string, mixed> */
class User implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $username = null,
        public bool $isBot = false,
        public bool $isSelf = false,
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
            'is_bot' => $this->isBot,
            'is_self' => $this->isSelf,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStoredArray(array $data): self
    {
        return new self(
            id: (string) Arr::get($data, 'id', ''),
            name: Arr::get($data, 'name'),
            username: Arr::get($data, 'username'),
            isBot: (bool) Arr::get($data, 'is_bot', false),
            isSelf: (bool) Arr::get($data, 'is_self', false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
