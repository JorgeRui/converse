<?php

declare(strict_types=1);

namespace Laravel\Converse\Accounts;

use Closure;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\AuthorizesAccounts;
use Laravel\Converse\Contracts\Drivers\SuppliesParticipant;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Thread;

class RequireLinkedAccount
{
    public function __construct(protected AccountLinker $linker, protected BotRegistrar $registrar) {}

    public function handle(BotEvent $event, Closure $next): mixed
    {
        $driver = $event->thread()->driver();

        if ($driver instanceof WebDriver || $driver instanceof SuppliesParticipant || $event->user()->isAnonymous()) {
            return $next($event);
        }

        $connection = $event->thread()->connection();

        if ($this->linker->find($connection, $event->user()) instanceof LinkedAccount) {
            return $next($event);
        }

        if ($this->linker->key($connection, $event->user()) !== null && ($event instanceof Message || $event instanceof Command || $event instanceof Action)) {
            $this->prompt($event);
        }

        return null;
    }

    protected function prompt(Message|Command|Action $event): void
    {
        $thread = $event->thread();
        $driver = $thread->driver();

        if ($driver instanceof AuthorizesAccounts && ! $event->isDirectMessage()) {
            if ($this->linker->firstPublicPrompt($event)) {
                $thread->send($this->card($event, $thread));
            }

            return;
        }

        if ($event->isDirectMessage()) {
            $thread->send($this->card($event, $thread));

            return;
        }

        if ($driver instanceof SupportsSendEphemeralMessages) {
            $thread->sendEphemeral($this->card($event, $thread, ephemeral: true), $event->user());

            return;
        }

        if ($driver instanceof SupportsOpenDirectMessages && $this->promptPrivately($event)) {
            return;
        }

        if ($this->linker->firstPublicPrompt($event)) {
            $thread->send($this->directMessagePrompt());
        }
    }

    protected function promptPrivately(Message|Command|Action $event): bool
    {
        $thread = $event->thread();

        try {
            $direct = $this->registrar->directMessage($thread->connection(), $event->user(), $thread->bot());

            $direct->send($this->card($event, $direct));
        } catch (DriverException) {
            return false;
        }

        return true;
    }

    protected function card(BotEvent $event, Thread $thread, bool $ephemeral = false): Card
    {
        $url = $this->linker->linkUrl($this->linker->request($event, $thread, $ephemeral));

        return Card::make('Connect your account')
            ->add(Text::make('Connect your '.config('app.name').' account to keep chatting.'))
            ->add(Actions::make(LinkButton::make('Connect account', $url)));
    }

    protected function directMessagePrompt(): string
    {
        return 'Send me a direct message to connect your '.config('app.name').' account.';
    }
}
