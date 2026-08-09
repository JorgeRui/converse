<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\AttachmentType;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsPolling;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\ThreadId;
use Override;
use RuntimeException;

class TelegramDriver extends Driver implements SupportsAttachments, SupportsChannelInfo, SupportsDirectMessages, SupportsHistory, SupportsMessageDeletion, SupportsPolling, SupportsReactions, SupportsTyping
{
    /** @var array<string, AttachmentType> */
    protected const array ATTACHMENTS = [
        'photo' => AttachmentType::Image,
        'document' => AttachmentType::File,
        'audio' => AttachmentType::Audio,
        'voice' => AttachmentType::Audio,
        'video' => AttachmentType::Video,
        'video_note' => AttachmentType::Video,
        'animation' => AttachmentType::Video,
    ];

    // Telegram omits "message_reaction" unless it is requested, so this list must reach both getUpdates and setWebhook.
    /** @var array<int, string> */
    public const array UPDATES = ['message', 'callback_query', 'message_reaction'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, protected ThreadStore $store)
    {
        parent::__construct($config);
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
        $threadId = $this->threadId($message);
        $author = $this->author($message['from'] ?? []);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');

        if ($this->isCommand($message)) {
            [$command, $arguments] = $this->parseCommand($text);

            yield new Command($threadId, $command, $author, $arguments, $id, $message);

            return;
        }

        $this->store->pushHistory($threadId, [
            'id' => (string) ($message['message_id'] ?? ''),
            'text' => $text,
            'author' => $author->id,
            'name' => $author->name,
            'is_bot' => $author->isBot,
        ]);

        yield new Message(
            threadId: $threadId,
            text: $text,
            author: $author,
            isMention: $this->isMention($text),
            isDirectMessage: ($message['chat']['type'] ?? null) === 'private',
            id: $id,
            raw: $message,
            attachments: $this->attachments($message),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<int, Attachment>
     */
    protected function attachments(array $message): array
    {
        $attachments = [];

        foreach (self::ATTACHMENTS as $key => $type) {
            $file = $message[$key] ?? null;

            if ($key === 'photo' && is_array($file)) {
                $file = collect($file)->sortBy('file_size')->last();
            }

            if (! is_array($file)) {
                continue;
            }

            if (! isset($file['file_id'])) {
                continue;
            }

            $attachments[] = Attachment::fromConnection(
                connection: $this->connection(),
                reference: (string) $file['file_id'],
                name: $file['file_name'] ?? null,
                mimeType: $file['mime_type'] ?? null,
                size: isset($file['file_size']) ? (int) $file['file_size'] : null,
                width: isset($file['width']) ? (int) $file['width'] : null,
                height: isset($file['height']) ? (int) $file['height'] : null,
                type: $type,
            );
        }

        return $attachments;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function callbackEvent(array $query, ?string $id): Action
    {
        $this->api('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? '')]);

        [$actionId, $value] = array_pad(explode('|', (string) ($query['data'] ?? ''), 2), 2, null);

        return new Action(
            threadId: $this->threadId($query['message'] ?? []),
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
        $old = $this->reactionEmojis($update['old_reaction'] ?? []);
        $new = $this->reactionEmojis($update['new_reaction'] ?? []);

        foreach (array_diff($new, $old) as $emoji) {
            yield $this->reactionEvent($update, $emoji, true, $id);
        }

        foreach (array_diff($old, $new) as $emoji) {
            yield $this->reactionEvent($update, $emoji, false, $id);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function reactionEmojis(mixed $reactions): array
    {
        $emojis = array_map(
            fn (mixed $reaction): string => (string) (((array) $reaction)['emoji'] ?? ''),
            array_values((array) $reactions),
        );

        return array_values(array_filter($emojis, fn (string $emoji): bool => $emoji !== ''));
    }

    /**
     * @param  array<string, mixed>  $update
     */
    protected function reactionEvent(array $update, string $emoji, bool $added, ?string $id): Reaction
    {
        return new Reaction(
            threadId: $this->threadId($update),
            emoji: $emoji,
            author: $this->author($update['user'] ?? []),
            messageId: isset($update['message_id']) ? (string) $update['message_id'] : null,
            added: $added,
            id: $id,
            raw: $update,
        );
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $params = $this->params($content);

        $params['chat_id'] = $threadId->channel;

        if ($threadId->thread !== null) {
            $params['message_thread_id'] = (int) $threadId->thread;
        }

        $result = $this->apiWithMarkdown('sendMessage', $params);

        $sent = new SentMessage($threadId, (string) ($result['message_id'] ?? ''), $result);

        $this->store->pushHistory($threadId, [
            'id' => $sent->id,
            'text' => (string) ($params['text'] ?? ''),
            'author' => 'bot',
            'name' => null,
            'is_bot' => true,
        ]);

        return $sent;
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId($this->connection(), $recipient);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $params = $this->params($content);

        $params['chat_id'] = $message->threadId->channel;
        $params['message_id'] = (int) $message->id;

        $result = $this->apiWithMarkdown('editMessageText', $params);

        return new SentMessage($message->threadId, $message->id, $result);
    }

    public function delete(SentMessage $message): void
    {
        $this->api('deleteMessage', [
            'chat_id' => $message->threadId->channel,
            'message_id' => (int) $message->id,
        ]);
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        // Telegram carries one file per message, so the text posts first and every file follows it.
        $sent = $content instanceof Card || (string) $content !== '' ? $this->send($threadId, $content) : null;

        foreach ($attachments as $attachment) {
            $uploaded = $this->upload($threadId, $attachment);
            $sent ??= $uploaded;
        }

        return $sent ?? throw new RuntimeException('Unable to send a message without content or attachments.');
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array
    {
        $file = $this->api('getFile', ['file_id' => $reference]);
        $token = $this->token('token');
        $path = (string) ($file['file_path'] ?? '');

        return ['url' => "https://api.telegram.org/file/bot{$token}/{$path}", 'headers' => []];
    }

    protected function upload(ThreadId $threadId, Attachment $attachment): SentMessage
    {
        [$method, $field] = match ($attachment->type) {
            AttachmentType::Image => ['sendPhoto', 'photo'],
            AttachmentType::Audio => ['sendAudio', 'audio'],
            AttachmentType::Video => ['sendVideo', 'video'],
            AttachmentType::File => ['sendDocument', 'document'],
        };

        $params = ['chat_id' => $threadId->channel];

        if ($threadId->thread !== null) {
            $params['message_thread_id'] = $threadId->thread;
        }

        $token = $this->token('token');

        $result = (array) Http::timeout((int) config('converse.attachments.timeout'))
            ->attach($field, $attachment->contents(), $attachment->name ?? $field)
            ->post("https://api.telegram.org/bot{$token}/{$method}", $params)
            ->throw()
            ->json('result', []);

        return new SentMessage($threadId, (string) ($result['message_id'] ?? ''), $result);
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->api('setMessageReaction', [
            'chat_id' => $message->threadId->channel,
            'message_id' => (int) $message->id,
            'reaction' => [['type' => 'emoji', 'emoji' => Emoji::unicode($emoji)]],
        ]);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        // Telegram allows one bot reaction per message, so clearing the list is the only removal.
        $this->api('setMessageReaction', [
            'chat_id' => $message->threadId->channel,
            'message_id' => (int) $message->id,
            'reaction' => [],
        ]);
    }

    public function typing(ThreadId $threadId): void
    {
        $this->api('sendChatAction', ['chat_id' => $threadId->channel, 'action' => 'typing']);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable
    {
        foreach (array_reverse($this->store->history($threadId)) as $entry) {
            yield $this->historyMessage($threadId, $entry);
        }
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(ThreadId $threadId): iterable
    {
        foreach ($this->store->history($threadId) as $entry) {
            yield $this->historyMessage($threadId, $entry);
        }
    }

    public function channelInfo(ThreadId $threadId): ChannelInfo
    {
        $chat = $this->api('getChat', ['chat_id' => $threadId->channel]);
        $private = ($chat['type'] ?? null) === 'private';

        return new ChannelInfo(
            id: (string) ($chat['id'] ?? $threadId->channel),
            name: $chat['title'] ?? $chat['username'] ?? $chat['first_name'] ?? null,
            isDirectMessage: $private,
            memberCount: $private ? null : $this->memberCount($threadId),
            raw: $chat,
        );
    }

    protected function memberCount(ThreadId $threadId): ?int
    {
        // getChatMemberCount answers with a bare integer, which api() wraps into a single-element array.
        $result = array_values($this->api('getChatMemberCount', ['chat_id' => $threadId->channel]));

        return $result === [] ? null : (int) $result[0];
    }

    #[Override]
    public function mention(Author|string $user): string
    {
        $username = $user instanceof Author ? $user->username : null;

        if ($username !== null) {
            return '@'.Str::ltrim($username, '@');
        }

        $id = $this->userId($user);
        $label = $user instanceof Author ? $user->name ?? $id : $id;

        return '['.Str::replace(['[', ']'], ['\[', '\]'], $label)."](tg://user?id={$id})";
    }

    /** @param array<string, mixed> $entry */
    protected function historyMessage(ThreadId $threadId, array $entry): Message
    {
        return new Message(
            threadId: $threadId,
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
    protected function params(Card|Markdown|string $content): array
    {
        $params = $content instanceof Card
            ? KeyboardRenderer::render($content)
            : ['text' => (string) $content];
        unset($params['chat_id'], $params['message_thread_id'], $params['message_id']);

        return $params;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function threadId(array $message): ThreadId
    {
        return new ThreadId(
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
        return array_any(
            (array) ($message['entities'] ?? []),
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
            if (($params['parse_mode'] ?? null) === 'HTML') {
                $params['text'] = html_entity_decode(strip_tags((string) ($params['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            unset($params['parse_mode']);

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
