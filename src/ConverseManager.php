<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Support\MultipleInstanceManager;
use InvalidArgumentException;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Models\Message;
use Laravel\Converse\Models\Thread;

class ConverseManager extends MultipleInstanceManager
{
    /** @var class-string<Thread> */
    public static string $threadModel = Thread::class;

    /** @var class-string<Message> */
    public static string $messageModel = Message::class;

    public function getDefaultInstance(): never
    {
        throw new InvalidArgumentException('Converse does not support a default connection. Request one by name.');
    }

    /**
     * @param  string  $name
     */
    public function setDefaultInstance($name): never
    {
        throw new InvalidArgumentException('Converse does not support a default connection.');
    }

    /**
     * @param  string  $name
     * @return array<string, mixed>
     */
    public function getInstanceConfig($name): array
    {
        $config = $this->config->get("converse.connections.{$name}");

        if (! is_array($config)) {
            throw new InvalidArgumentException("Converse connection [{$name}] is not defined.");
        }

        return ['name' => $name] + $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createSlackDriver(array $config): SlackDriver
    {
        return new SlackDriver($config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createTelegramDriver(array $config): TelegramDriver
    {
        return new TelegramDriver($config, $this->app->make(ThreadCoordinator::class));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createWhatsAppDriver(array $config): WhatsAppDriver
    {
        return new WhatsAppDriver($config);
    }
}
