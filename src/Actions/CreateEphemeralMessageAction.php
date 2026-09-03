<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

class CreateEphemeralMessageAction extends Action
{
    public function __construct(
        protected CreateMessageAction $createMessageAction,
        protected ThreadContext $context,
        protected BotRegistrar $registrar,
    ) {}

    public function handle(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $driver = $this->optionalDriverFor($thread, SupportsCreateEphemeralMessages::class);
        $user = $thread->user();

        if ($user instanceof User && $driver instanceof SupportsCreateEphemeralMessages) {
            return $this->context->for($thread, fn (): SentMessage => $driver->createEphemeralMessage($thread, $content, $user));
        }

        if ($thread->isDirectMessage()) {
            return $this->createMessageAction->handle($thread, $content);
        }

        if (! $user instanceof User) {
            throw new UnsupportedCapabilityException('Unable to send an ephemeral message without a recipient.');
        }

        $this->driverFor($thread, SupportsCreateDirectMessages::class, Capability::CreateEphemeralMessage, Capability::CreateDirectMessage);

        return $this->createMessageAction->handle($thread, $content, $this->registrar->sendDirectMessage($thread->connection(), $user, $thread->bot()));
    }
}
