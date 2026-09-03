<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Illuminate\Support\Facades\Date;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\User;

class CreateIncomingMessageAction
{
    public function __construct(protected BotRegistrar $registrar) {}

    public function handle(Thread $thread, string $prompt, ?string $as = null): void
    {
        $bot = $thread->bot() ?? throw new InvalidBotException('Unable to ask a thread that is not bound to a bot.');

        if (! $this->registrar->registered($bot)->isAgentBot()) {
            throw new InvalidBotException("Bot [{$bot}] has no agent, so it cannot be asked. Define the bot with [Converse::agent()].");
        }

        $this->registrar->incoming($bot, new Message(
            threadId: $thread->threadId(),
            text: $prompt,
            user: new User(''),
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: $thread->isDirectMessage(),
            isScheduled: true,
            id: $as === null ? null : "schedule:{$bot}:{$as}",
        ));
    }
}
