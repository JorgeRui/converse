<?php

declare(strict_types=1);

namespace Laravel\Converse\Facades;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Facade;
use Laravel\Converse\Ai\Tools\ToolBuilder;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;

/**
 * @method static Bot bot(string $name, class-string|Closure ...$handlers)
 * @method static Bot agent(string $name, class-string|Closure $agent, class-string ...$handlers)
 * @method static bool has(string $name)
 * @method static Bot registered(string $name)
 * @method static array<string, Bot> bots()
 * @method static Driver connection(string $name)
 * @method static Driver connectionFor(string $bot, string $name)
 * @method static void extend(string $driver, Closure $callback)
 * @method static void resolveUsersUsing(Closure $resolver)
 * @method static Authenticatable|array<string, mixed>|null resolveUser(Author $author, string $connection)
 * @method static Thread threadFor(ThreadId $threadId, ?Author $author = null, bool $directMessage = false, ?string $bot = null)
 * @method static Channel channelFor(ChannelId $channelId, ?Author $author = null, bool $directMessage = false, ?string $bot = null)
 * @method static Thread sendDirectMessage(string $connection, Author|string $recipient, ?string $bot = null)
 * @method static ConverseFake fake()
 * @method static ToolBuilder tools()
 * @method static void incoming(string $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event)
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
