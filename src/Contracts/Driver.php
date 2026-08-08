<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Http\Request;
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface Driver
{
    public function connection(): string;

    public function platform(): string;

    public function verify(Request $request): bool;

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command|ModalSubmission|ModalClosed>
     */
    public function events(array $payload): iterable;

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage;

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage;
}
