<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use JsonSerializable;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;

/** @implements Arrayable<string, mixed> */
class Approval implements Arrayable, JsonSerializable
{
    public const string APPROVE_ACTION = 'converse-approve-tools';

    public const string REJECT_ACTION = 'converse-reject-tools';

    /** @var Collection<int, ApprovalTool> */
    protected Collection $tools;

    /**
     * @param  iterable<int, ApprovalTool>  $tools
     */
    public function __construct(protected string $token, iterable $tools)
    {
        $this->tools = Collection::make($tools)->values();
    }

    public function token(): string
    {
        return $this->token;
    }

    /**
     * @return Collection<int, ApprovalTool>
     */
    public function tools(): Collection
    {
        return $this->tools;
    }

    public function toCard(): Card
    {
        return Card::make('Approval required')->withChildren(
            Text::make('The agent wants to use: '.$this->tools->map(fn (ApprovalTool $tool): string => $tool->name())->join(', ')),
            Actions::make(
                Button::make(static::APPROVE_ACTION)->withLabel('Approve')->withValue($this->token)->primary(),
                Button::make(static::REJECT_ACTION)->withLabel('Reject')->withValue($this->token)->danger(),
            ),
        );
    }

    public static function decisionCard(bool $approved): Card
    {
        return Card::make(($approved ? 'Approved' : 'Rejected').' tool request');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'tools' => $this->tools->toArray(),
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
