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
        $key = $this->linker->key($connection, $event->user());

        if ($key === null) {
            return null;
        }

        if ($this->linker->linked($connection, $key) instanceof LinkedAccount) {
            return $next($event);
        }

        if ($event instanceof Message || $event instanceof Command || $event instanceof Action) {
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
                $thread->send($this->card($this->linkUrl($event, $thread)));
            }

            return;
        }

        if ($event->isDirectMessage()) {
            $thread->send($this->card($this->linkUrl($event, $thread)));

            return;
        }

        if ($driver instanceof SupportsSendEphemeralMessages) {
            $thread->sendEphemeral($this->card($this->linkUrl($event, $thread, ephemeral: true)), $event->user());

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

            $direct->send($this->card($this->linkUrl($event, $direct)));
        } catch (DriverException) {
            return false;
        }

        return true;
    }

    protected function linkUrl(BotEvent $event, Thread $thread, bool $ephemeral = false): string
    {
        return $this->linker->linkUrl($this->linker->request($event, $thread, $ephemeral));
    }

    protected function card(string $url): Card
    {
        return Card::make(__('converse::messages.accounts.title'))
            ->add(Text::make(__('converse::messages.accounts.prompt', ['app' => config('app.name')])))
            ->add(Actions::make(LinkButton::make(__('converse::messages.accounts.button'), $url)));
    }

    protected function directMessagePrompt(): string
    {
        return __('converse::messages.accounts.direct_message', ['app' => config('app.name')]);
    }
}
