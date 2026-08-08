<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

class ModalResponse
{
    /** @param array<string, string> $errors */
    protected function __construct(
        public string $action,
        public array $errors = [],
        public ?Modal $modal = null,
    ) {}

    public static function close(): self
    {
        return new self('close');
    }

    public static function clear(): self
    {
        return new self('clear');
    }

    /** @param array<string, string> $errors */
    public static function errors(array $errors): self
    {
        return new self('errors', $errors);
    }

    public static function update(Modal $modal): self
    {
        return new self('update', modal: $modal);
    }

    public static function push(Modal $modal): self
    {
        return new self('push', modal: $modal);
    }
}
