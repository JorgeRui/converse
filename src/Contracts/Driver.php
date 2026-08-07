<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Http\Request;
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;

interface Driver
{
    public function connection(): string;

    public function platform(): string;

    public function handles(Request $request): bool;

    public function verify(Request $request): bool;

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable;

    public function send(ConversationKey $key, Card|string $content): SentMessage;

    public function edit(SentMessage $message, Card|string $content): SentMessage;
}
