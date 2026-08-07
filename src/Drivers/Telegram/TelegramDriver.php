<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Action;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsPolling;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ConversationStore;

class TelegramDriver extends Driver implements SupportsHistory, SupportsPolling, SupportsReactions, SupportsTyping
{
    // Telegram omits "message_reaction" unless it is requested, so this list must reach both getUpdates and setWebhook.
    /** @var array<int, string> */
    public const array UPDATES = ['message', 'callback_query', 'message_reaction'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, protected ConversationStore $store)
    {
        parent::__construct($config);
    }

    public function handles(Request $request): bool
    {
        return $request->hasHeader('X-Telegram-Bot-Api-Secret-Token') || $request->has('update_id');
    }

    public function verify(Request $request): bool
    {
        $secret = (string) ($this->config['webhook_secret'] ?? '');

        if ($secret === '') {
            return true;
        }

        return hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        $id = isset($payload['update_id']) ? (string) $payload['update_id'] : null;

        if (isset($payload['message'])) {
            yield from $this->messageEvents($payload['message'], $id);
        }

        if (isset($payload['callback_query'])) {
            yield $this->callbackEvent($payload['callback_query'], $id);
        }

        if (isset($payload['message_reaction'])) {
            yield from $this->reactionEvents($payload['message_reaction'], $id);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return iterable<int, Message|Command>
     */
    protected function messageEvents(array $message, ?string $id): iterable
    {
        $key = $this->key($message);
        $author = $this->author($message['from'] ?? []);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');

        if ($this->isCommand($message)) {
            [$command, $arguments] = $this->parseCommand($text);

            yield new Command($key, $command, $author, $arguments, $id, $message);

            return;
        }

        $this->store->pushHistory($key, [
            'id' => (string) ($message['message_id'] ?? ''),
            'text' => $text,
            'author' => $author->id,
            'name' => $author->name,
            'is_bot' => $author->isBot,
        ]);

        yield new Message(
            key: $key,
            text: $text,
            author: $author,
            isMention: $this->isMention($text),
            isDirectMessage: ($message['chat']['type'] ?? null) === 'private',
            id: $id,
            raw: $message,
        );
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function callbackEvent(array $query, ?string $id): Action
    {
        $this->api('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? '')]);

        [$actionId, $value] = array_pad(explode('|', (string) ($query['data'] ?? ''), 2), 2, null);

        return new Action(
            key: $this->key($query['message'] ?? []),
            actionId: (string) $actionId,
            author: $this->author($query['from'] ?? []),
            value: $value,
            messageId: isset($query['message']['message_id']) ? (string) $query['message']['message_id'] : null,
            id: $id,
            raw: $query,
        );
    }

    /**
     * @param  array<string, mixed>  $update
     * @return iterable<int, Reaction>
     */
    protected function reactionEvents(array $update, ?string $id): iterable
    {
        $old = collect((array) ($update['old_reaction'] ?? []))->pluck('emoji');

        foreach ($update['new_reaction'] ?? [] as $reaction) {
            $emoji = (string) ($reaction['emoji'] ?? '');

            if ($emoji === '' || $old->containsStrict($emoji)) {
                continue;
            }

            yield new Reaction(
                key: $this->key($update),
                emoji: $emoji,
                author: $this->author($update['user'] ?? []),
                messageId: isset($update['message_id']) ? (string) $update['message_id'] : null,
                id: $id,
                raw: $update,
            );
        }
    }

    public function send(ConversationKey $key, Card|string $content): SentMessage
    {
        $params = $this->params($content);

        $params['chat_id'] = $key->channel;

        if ($key->thread !== null) {
            $params['message_thread_id'] = (int) $key->thread;
        }

        $result = $this->apiWithMarkdown('sendMessage', $params);

        $sent = new SentMessage($key, (string) ($result['message_id'] ?? ''), $result);

        $this->store->pushHistory($key, [
            'id' => $sent->id,
            'text' => (string) ($params['text'] ?? ''),
            'author' => 'bot',
            'name' => null,
            'is_bot' => true,
        ]);

        return $sent;
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        $params = $this->params($content);

        $params['chat_id'] = $message->key->channel;
        $params['message_id'] = (int) $message->id;

        $result = $this->apiWithMarkdown('editMessageText', $params);

        return new SentMessage($message->key, $message->id, $result);
    }

    public function react(SentMessage $message, string $emoji): void
    {
        $this->api('setMessageReaction', [
            'chat_id' => $message->key->channel,
            'message_id' => (int) $message->id,
            'reaction' => [['type' => 'emoji', 'emoji' => $emoji]],
        ]);
    }

    public function typing(ConversationKey $key): void
    {
        $this->api('sendChatAction', ['chat_id' => $key->channel, 'action' => 'typing']);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(ConversationKey $key): iterable
    {
        foreach ($this->store->history($key) as $entry) {
            yield new Message(
                key: $key,
                text: (string) ($entry['text'] ?? ''),
                author: new Author(
                    id: (string) ($entry['author'] ?? ''),
                    name: $entry['name'] ?? null,
                    isBot: (bool) ($entry['is_bot'] ?? false),
                ),
                id: (string) ($entry['id'] ?? ''),
                raw: $entry,
            );
        }
    }

    /**
     * @return array<int, array<mixed>>
     */
    public function updates(int $offset, int $timeout = 30): array
    {
        $result = $this->api('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => self::UPDATES,
        ], $timeout + 10);

        return collect($result)
            ->filter(fn (mixed $update): bool => is_array($update))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function params(Card|string $content): array
    {
        return $content instanceof Card
            ? (new KeyboardRenderer)->render($content)
            : ['text' => $content];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function key(array $message): ConversationKey
    {
        return new ConversationKey(
            $this->connection(),
            (string) ($message['chat']['id'] ?? ''),
            isset($message['message_thread_id']) ? (string) $message['message_thread_id'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function author(array $user): Author
    {
        return new Author(
            id: (string) ($user['id'] ?? ''),
            name: Str::trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? '')) ?: null,
            username: $user['username'] ?? null,
            isBot: (bool) ($user['is_bot'] ?? false),
            raw: $user,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function isCommand(array $message): bool
    {
        return collect((array) ($message['entities'] ?? []))->contains(
            fn (array $entity): bool => ($entity['type'] ?? null) === 'bot_command'
                && ($entity['offset'] ?? null) === 0,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function parseCommand(string $text): array
    {
        [$command, $arguments] = array_pad(explode(' ', $text, 2), 2, '');

        return [Str::ltrim(Str::before($command, '@'), '/'), Str::trim($arguments)];
    }

    protected function isMention(string $text): bool
    {
        $username = (string) ($this->config['username'] ?? '');

        return $username !== '' && Str::contains($text, '@'.Str::ltrim($username, '@'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function apiWithMarkdown(string $method, array $params): array
    {
        try {
            return $this->api($method, $params + ['parse_mode' => 'Markdown']);
        } catch (RequestException) {
            return $this->api($method, $params);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params, int $timeout = 30): array
    {
        $token = $this->token('token');

        $response = Http::timeout($timeout)
            ->asJson()
            ->post("https://api.telegram.org/bot{$token}/{$method}", $params)
            ->throw();

        return (array) $response->json('result', []);
    }
}
