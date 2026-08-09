<?php

declare(strict_types=1);

namespace Laravel\Converse\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;

/**
 * @method static Bot bot(string $name)
 * @method static bool has(string $name)
 * @method static array<string, Bot> bots()
 * @method static \Laravel\Converse\Contracts\Driver connection(string $name)
 * @method static \Laravel\Converse\Contracts\Driver connectionFor(string $bot, ?string $name = null)
 * @method static void extend(string $driver, Closure $callback)
 * @method static void resolveUsersUsing(Closure $resolver)
 * @method static \Illuminate\Contracts\Auth\Authenticatable|null resolveUser(\Laravel\Converse\Author $author, string $connection)
 * @method static \Laravel\Converse\Thread thread(string $connection, string $channel, ?string $thread = null)
 * @method static \Laravel\Converse\Thread threadFor(\Laravel\Converse\ThreadId $threadId, ?\Laravel\Converse\Author $author = null, bool $directMessage = false)
 * @method static \Laravel\Converse\Thread sendDirectMessage(string $connection, \Laravel\Converse\Author|string $recipient)
 * @method static \Laravel\Converse\Testing\ConverseFake fake()
 * @method static \Laravel\Converse\Ai\Tools\ToolBuilder tools()
 * @method static void incoming(string $bot, \Laravel\Converse\Message|\Laravel\Converse\Action|\Laravel\Converse\Reaction|\Laravel\Converse\Command|\Laravel\Converse\ModalSubmission|\Laravel\Converse\ModalClosed $event)
 *
 * @see BotRegistrar
 */
class Converse extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BotRegistrar::class;
    }
}
