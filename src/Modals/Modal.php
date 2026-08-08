<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class Modal
{
    public ?string $title;

    public string $submitLabel = 'Submit';

    public string $closeLabel = 'Cancel';

    public bool $notifyOnClose = false;

    public ?string $metadata = null;

    /** @var array<int, Input> */
    public array $inputs = [];

    /** @var array<string, array<string, mixed>> */
    public array $raw = [];

    public function __construct(public string $id, ?string $title = null)
    {
        $this->title = $title;
    }

    public static function make(string $id, ?string $title = null): static
    {
        return new static($id, $title);
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function submitLabel(string $label): static
    {
        $this->submitLabel = $label;

        return $this;
    }

    public function closeLabel(string $label): static
    {
        $this->closeLabel = $label;

        return $this;
    }

    public function notifyOnClose(bool $notify = true): static
    {
        $this->notifyOnClose = $notify;

        return $this;
    }

    public function metadata(?string $metadata): static
    {
        $this->metadata = $metadata;

        return $this;
    }

    public function inputs(Input ...$inputs): static
    {
        $this->inputs = array_values($inputs);

        return $this;
    }

    /** @param array<string, mixed> $payload */
    public function raw(string $platform, array $payload): static
    {
        $this->raw[$platform] = $payload;

        return $this;
    }
}
