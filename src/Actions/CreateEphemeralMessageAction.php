<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class CreateEphemeralMessageAction extends Action
{
    public function __construct(
        protected CreateMessageAction $createMessageAction,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $driver = $this->optionalDriverFor($thread, SupportsCreateEphemeralMessages::class);
        $user = $thread->user();

        if ($user instanceof User && $driver instanceof SupportsCreateEphemeralMessages) {
            return $this->context->for($thread, fn (): SentMessage => $driver->sendEphemeral($thread->threadId(), $content, $user));
        }

        if ($thread->isDirectMessage()) {
            return $this->createMessageAction->handle($thread, $content);
        }

        if (! $user instanceof User) {
            throw new UnsupportedCapabilityException('Unable to send an ephemeral message without a recipient.');
        }

        $directMessage = $this
            ->driverFor($thread, SupportsCreateDirectMessages::class, Capability::CreateEphemeralMessage, Capability::CreateDirectMessage)
            ->openDirectMessage($user->id);

        return $this->createMessageAction->handle($thread, $content, new ThreadId(
            $thread->threadId()->connection,
            $directMessage->channel,
            $directMessage->thread,
        ));
    }
}
