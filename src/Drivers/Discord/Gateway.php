<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

class Gateway
{
    public const int DISPATCH = 0;

    public const int HEARTBEAT = 1;

    public const int IDENTIFY = 2;

    public const int RESUME = 6;

    public const int RECONNECT = 7;

    public const int INVALID_SESSION = 9;

    public const int HELLO = 10;

    public const int HEARTBEAT_ACK = 11;

    public const string URL = 'wss://gateway.discord.gg/?v=10&encoding=json';

    public const int INTENTS = 13825;

    /** @var array<int, string> */
    public const array EVENTS = ['MESSAGE_CREATE', 'MESSAGE_UPDATE', 'MESSAGE_REACTION_ADD', 'MESSAGE_REACTION_REMOVE'];

    public ?int $sequence = null;

    public ?string $session = null;

    public ?string $resumeUrl = null;

    public int $interval = 0;

    public bool $reconnect = false;

    protected bool $heartbeatAcknowledged = true;

    public function __construct(protected string $token, protected int $intents = self::INTENTS) {}

    /**
     * @param  array<string, mixed>  $frame
     * @return array<int, array<string, mixed>>
     */
    public function receive(array $frame): array
    {
        if (isset($frame['s'])) {
            $this->sequence = (int) $frame['s'];
        }

        return match ((int) ($frame['op'] ?? -1)) {
            self::HELLO => $this->hello($frame),
            self::DISPATCH => $this->dispatched($frame),
            self::HEARTBEAT => [$this->heartbeat()],
            self::RECONNECT => $this->disconnect(resumable: true),
            self::INVALID_SESSION => $this->disconnect(resumable: ($frame['d'] ?? false) === true),
            self::HEARTBEAT_ACK => $this->acknowledgeHeartbeat(),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $frame
     */
    public function dispatchable(array $frame): bool
    {
        return (int) ($frame['op'] ?? -1) === self::DISPATCH
            && in_array($frame['t'] ?? null, self::EVENTS, true);
    }

    public function url(): string
    {
        return $this->session === null || $this->resumeUrl === null
            ? self::URL
            : $this->resumeUrl.'/?v=10&encoding=json';
    }

    /**
     * @return array<string, mixed>
     */
    public function heartbeat(): array
    {
        $this->heartbeatAcknowledged = false;

        return ['op' => self::HEARTBEAT, 'd' => $this->sequence];
    }

    public function heartbeatAcknowledged(): bool
    {
        return $this->heartbeatAcknowledged;
    }

    /**
     * @param  array<string, mixed>  $frame
     */
    public function eventId(array $frame): ?string
    {
        if (! isset($frame['s'])) {
            return null;
        }

        $sequence = (string) $frame['s'];

        return $this->session === null ? $sequence : $this->session.':'.$sequence;
    }

    /**
     * @param  array<string, mixed>  $frame
     * @return array<int, array<string, mixed>>
     */
    protected function hello(array $frame): array
    {
        $this->interval = (int) ($frame['d']['heartbeat_interval'] ?? 0);
        $this->reconnect = false;
        $this->heartbeatAcknowledged = true;

        return [$this->session === null ? $this->identify() : $this->resume()];
    }

    /**
     * @param  array<string, mixed>  $frame
     * @return array<int, array<string, mixed>>
     */
    protected function dispatched(array $frame): array
    {
        if (($frame['t'] ?? null) === 'READY') {
            $this->session = (string) ($frame['d']['session_id'] ?? '');
            $this->resumeUrl = $frame['d']['resume_gateway_url'] ?? null;
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function disconnect(bool $resumable): array
    {
        $this->reconnect = true;

        if (! $resumable) {
            $this->session = null;
            $this->sequence = null;
            $this->resumeUrl = null;
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function acknowledgeHeartbeat(): array
    {
        $this->heartbeatAcknowledged = true;

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function identify(): array
    {
        return [
            'op' => self::IDENTIFY,
            'd' => [
                'token' => $this->token,
                'intents' => $this->intents,
                'properties' => ['os' => PHP_OS_FAMILY, 'browser' => 'laravel-converse', 'device' => 'laravel-converse'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resume(): array
    {
        return [
            'op' => self::RESUME,
            'd' => ['token' => $this->token, 'session_id' => $this->session, 'seq' => $this->sequence],
        ];
    }
}
