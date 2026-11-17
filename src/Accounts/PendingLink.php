<?php

declare(strict_types=1);

namespace Laravel\Converse\Accounts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class PendingLink
{
    public function __construct(
        protected string $token,
        protected string $bot,
        protected string $connection,
        protected User $user,
        protected Thread $thread,
        protected bool $ephemeral,
        protected ?int $messageId,
        protected CarbonImmutable $expiresAt,
    ) {}

    public function token(): string
    {
        return $this->token;
    }

    public function bot(): string
    {
        return $this->bot;
    }

    public function connection(): string
    {
        return $this->connection;
    }

    public function platform(): string
    {
        return (string) config("converse.connections.{$this->connection}.driver", $this->connection);
    }

    public function user(): User
    {
        return $this->user;
    }

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function isEphemeral(): bool
    {
        return $this->ephemeral;
    }

    public function messageId(): ?int
    {
        return $this->messageId;
    }

    public function expiresAt(): CarbonImmutable
    {
        return $this->expiresAt;
    }

    public function url(): string
    {
        return route('converse.accounts.link.store', ['token' => $this->token]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toStoredArray(): array
    {
        return [
            'token' => $this->token,
            'bot' => $this->bot,
            'connection' => $this->connection,
            'user' => $this->user->toArray(),
            'thread' => $this->thread->encode(),
            'direct_message' => $this->thread->isDirectMessage(),
            'ephemeral' => $this->ephemeral,
            'message_id' => $this->messageId,
            'expires_at' => $this->expiresAt->getTimestamp(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStoredArray(array $data): static
    {
        $user = User::fromStoredArray((array) Arr::get($data, 'user', []));
        $bot = (string) Arr::get($data, 'bot', '');

        return new static(
            token: (string) Arr::get($data, 'token', ''),
            bot: $bot,
            connection: (string) Arr::get($data, 'connection', ''),
            user: $user,
            thread: Thread::decode((string) Arr::get($data, 'thread', ''), $user, (bool) Arr::get($data, 'direct_message', false), $bot),
            ephemeral: (bool) Arr::get($data, 'ephemeral', false),
            messageId: is_numeric($id = Arr::get($data, 'message_id')) ? (int) $id : null,
            expiresAt: CarbonImmutable::createFromTimestamp((int) Arr::get($data, 'expires_at', 0)),
        );
    }
}
