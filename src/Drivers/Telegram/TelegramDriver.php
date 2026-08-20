<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Closure;
use DateTimeImmutable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\Drivers\ResolvesAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsListening;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use Override;
use RuntimeException;

class TelegramDriver extends Driver implements ResolvesAttachments, SupportsAttachments, SupportsChannelInfo, SupportsDirectMessages, SupportsListening, SupportsMessageDeletion, SupportsMessageEditing, SupportsReactions, SupportsTyping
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

    /** @var array<int, string> */
    public const array UPDATES = ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, protected ThreadCoordinator $coordinator)
    {
        parent::__construct($config);
    }

    public function verify(Request $request): bool
    {
        $secret = (string) ($this->config['webhook_secret'] ?? '');

        return $secret !== ''
            && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        $eventId = isset($payload['update_id']) ? (string) $payload['update_id'] : null;

        $message = $payload['message'] ?? $payload['edited_message'] ?? $payload['channel_post'] ?? $payload['edited_channel_post'] ?? null;

        if (is_array($message)) {
            yield from $this->messageEvents($message, $eventId);
        }

        if (isset($payload['callback_query'])) {
            yield $this->callbackEvent($payload['callback_query'], $eventId);
        }

        if (isset($payload['message_reaction'])) {
            yield from $this->reactionEvents($payload['message_reaction'], $eventId);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return iterable<int, Message|Command>
     */
    protected function messageEvents(array $message, ?string $eventId): iterable
    {
        $threadId = $this->threadId($message);
        $author = $this->author($message['from'] ?? $message['sender_chat'] ?? $message['chat'] ?? []);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $isDirectMessage = ($message['chat']['type'] ?? null) === 'private';

        if ($this->isCommand($message)) {
            [$command, $arguments] = $this->parseCommand($text);

            yield new Command($threadId, $command, $author, $arguments, $eventId, $message, $isDirectMessage);

            return;
        }

        yield new Message(
            threadId: $threadId,
            text: $text,
            author: $author,
            isMention: $this->isMention($text),
            isDirectMessage: $isDirectMessage,
            id: $this->messageId($threadId, (string) ($message['message_id'] ?? '')),
            meta: ['raw' => $message],
            attachments: $this->attachments($message),
            eventId: $eventId,
            sentAt: $this->timestamp($message['date'] ?? null),
            editedAt: $this->timestamp($message['edit_date'] ?? null),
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

            if ($key === 'document' && isset($message['animation']['file_id']) && ($file['file_id'] ?? null) === $message['animation']['file_id']) {
                continue;
            }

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
        try {
            $this->api('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? '')]);
        } catch (RequestException) {
        }

        $data = (string) ($query['data'] ?? '');
        [$actionId, $value] = array_pad(explode('|', $data, 2), 2, null);

        if ($actionId === '') {
            $actionId = 'telegram_callback';
        }

        return new Action(
            threadId: $this->threadId($query['message'] ?? []),
            actionId: (string) $actionId,
            author: $this->author($query['from'] ?? []),
            value: $value,
            messageId: isset($query['message']['message_id']) ? (string) $query['message']['message_id'] : null,
            id: $id,
            raw: $query,
            isDirectMessage: ($query['message']['chat']['type'] ?? null) === 'private',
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
            yield $this->reactionEvent($update, $emoji, true, $id === null ? null : $id.':added:'.$emoji);
        }

        foreach (array_diff($old, $new) as $emoji) {
            yield $this->reactionEvent($update, $emoji, false, $id === null ? null : $id.':removed:'.$emoji);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function reactionEmojis(mixed $reactions): array
    {
        $emojis = array_map(
            fn (mixed $reaction): string => match (((array) $reaction)['type'] ?? null) {
                'emoji' => (string) (((array) $reaction)['emoji'] ?? ''),
                'custom_emoji' => 'custom_emoji:'.(((array) $reaction)['custom_emoji_id'] ?? ''),
                default => '',
            },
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
            author: $this->author($update['user'] ?? $update['actor_chat'] ?? []),
            messageId: isset($update['message_id']) ? (string) $update['message_id'] : null,
            added: $added,
            id: $id,
            raw: $update,
            isDirectMessage: ($update['chat']['type'] ?? null) === 'private',
        );
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        if ($content instanceof Card && ! isset($content->raw['telegram'])) {
            return $this->sendRichCard($threadId, $content);
        }

        $params = $this->params($content);

        $params['chat_id'] = $threadId->channel;

        if ($threadId->thread !== null) {
            $params['message_thread_id'] = (int) $threadId->thread;
        }

        $result = $this->apiWithMarkdown('sendMessage', $params, $content instanceof Markdown ? $content->content : null);

        return new SentMessage($threadId, (string) ($result['message_id'] ?? ''), $result);
    }

    protected function sendRichCard(ThreadId $threadId, Card $card): SentMessage
    {
        $params = KeyboardRenderer::renderRich($card);
        $params['chat_id'] = $threadId->channel;

        if ($threadId->thread !== null) {
            $params['message_thread_id'] = (int) $threadId->thread;
        }

        try {
            $result = $this->api('sendRichMessage', $params);
        } catch (RequestException $requestException) {
            if (! $this->unsupportedRichMessage($requestException)) {
                throw $requestException;
            }

            $fallback = KeyboardRenderer::render($card);
            $fallback['chat_id'] = $threadId->channel;

            if ($threadId->thread !== null) {
                $fallback['message_thread_id'] = (int) $threadId->thread;
            }

            $result = $this->apiWithMarkdown('sendMessage', $fallback);
        }

        return new SentMessage($threadId, (string) ($result['message_id'] ?? ''), $result);
    }

    protected function unsupportedRichMessage(RequestException $requestException): bool
    {
        return Str::contains(
            Str::lower((string) $requestException->response->json('description')),
            ['method not found', 'unsupported', 'rich_message', 'parse entities', "can't find end"],
        );
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId($this->connection(), $recipient);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $params = $content instanceof Card && ! isset($content->raw['telegram'])
            ? KeyboardRenderer::renderRich($content)
            : $this->params($content);

        $params['chat_id'] = $message->threadId->channel;
        $params['message_id'] = (int) $message->id;

        try {
            $result = $this->apiWithMarkdown('editMessageText', $params, $content instanceof Markdown ? $content->content : null);
        } catch (RequestException $requestException) {
            if (! $content instanceof Card || isset($content->raw['telegram']) || ! $this->unsupportedRichMessage($requestException)) {
                throw $requestException;
            }

            $params = KeyboardRenderer::render($content);
            $params['chat_id'] = $message->threadId->channel;
            $params['message_id'] = (int) $message->id;
            $result = $this->apiWithMarkdown('editMessageText', $params);
        }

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

        if ($path === '') {
            throw new RuntimeException('Telegram file response did not include a file path.');
        }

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
        $this->api('setMessageReaction', [
            'chat_id' => $message->threadId->channel,
            'message_id' => (int) $message->id,
            'reaction' => [],
        ]);
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        $params = ['chat_id' => $threadId->channel, 'action' => 'typing'];

        if ($threadId->thread !== null) {
            $params['message_thread_id'] = (int) $threadId->thread;
        }

        $this->api('sendChatAction', $params);
    }

    public function channelInfo(ChannelId $channelId): ChannelInfo
    {
        $chat = $this->api('getChat', ['chat_id' => $channelId->channel]);
        $private = ($chat['type'] ?? null) === 'private';

        return new ChannelInfo(
            id: (string) ($chat['id'] ?? $channelId->channel),
            name: $chat['title'] ?? $chat['username'] ?? $chat['first_name'] ?? null,
            isDirectMessage: $private,
            memberCount: $private ? null : $this->memberCount($channelId),
            raw: $chat,
        );
    }

    protected function memberCount(ChannelId $channelId): ?int
    {
        $result = array_values($this->api('getChatMemberCount', ['chat_id' => $channelId->channel]));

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

    public function listen(Closure $dispatch, ?int $seconds = null, bool $once = false): void
    {
        $offset = $this->coordinator->listenerOffset($this->connection());
        $timeout = (int) ($this->config['poll_timeout'] ?? 30);
        $stopAt = $seconds === null ? null : time() + $seconds;

        do {
            $updates = $this->updates($offset, $timeout);

            foreach ($updates as $update) {
                $dispatch($update);

                $offset = ((int) ($update['update_id'] ?? 0)) + 1;
                $this->coordinator->advanceListenerOffset($this->connection(), $offset);
            }

            if ($once && $updates !== []) {
                $this->updates($offset, 0);
            }
        } while (! $once && ($stopAt === null || time() < $stopAt));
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
        $params = match (true) {
            $content instanceof Card => KeyboardRenderer::render($content),
            $content instanceof Markdown => ['text' => MarkdownRenderer::render($content->content), 'parse_mode' => 'MarkdownV2'],
            default => ['text' => $content],
        };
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
            name: Str::trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? '')) ?: ($user['title'] ?? null),
            username: $user['username'] ?? null,
            isBot: (bool) ($user['is_bot'] ?? false),
            raw: $user,
            isCurrentBot: $this->isCurrentBot($user),
        );
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function isCurrentBot(array $user): bool
    {
        $username = Str::lower(Str::ltrim((string) ($this->config['username'] ?? ''), '@'));

        return $username !== ''
            && (bool) ($user['is_bot'] ?? false)
            && Str::lower(Str::ltrim((string) ($user['username'] ?? ''), '@')) === $username;
    }

    protected function messageId(ThreadId $threadId, string $messageId): string
    {
        return $threadId->channel.':'.$messageId;
    }

    protected function timestamp(mixed $timestamp): ?DateTimeImmutable
    {
        if (! is_int($timestamp) && ! is_numeric($timestamp)) {
            return null;
        }

        return (new DateTimeImmutable)->setTimestamp((int) $timestamp);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function isCommand(array $message): bool
    {
        $entities = isset($message['text']) ? $message['entities'] ?? [] : $message['caption_entities'] ?? [];
        $hasLeadingCommand = array_any(
            (array) $entities,
            fn (array $entity): bool => ($entity['type'] ?? null) === 'bot_command'
                && ($entity['offset'] ?? null) === 0,
        );

        if (! $hasLeadingCommand) {
            return false;
        }

        $command = explode(' ', (string) ($message['text'] ?? $message['caption'] ?? ''), 2)[0];
        $target = Str::after($command, '@');

        if (! Str::contains($command, '@') || $target === '') {
            return true;
        }

        $username = Str::lower(Str::ltrim((string) ($this->config['username'] ?? ''), '@'));

        return $username !== '' && Str::lower($target) === $username;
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
        $username = Str::ltrim((string) ($this->config['username'] ?? ''), '@');

        return $username !== '' && preg_match('/@'.preg_quote($username, '/').'(?![a-z0-9_-])/iu', $text) === 1;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function apiWithMarkdown(string $method, array $params, ?string $plainText = null): array
    {
        try {
            return $this->api($method, $params);
        } catch (RequestException $requestException) {
            if (! isset($params['parse_mode']) || ! Str::contains(Str::lower((string) $requestException->response->json('description')), ['parse entities', "can't find end"])) {
                throw $requestException;
            }

            if ($params['parse_mode'] === 'HTML') {
                $params['text'] = html_entity_decode(strip_tags((string) ($params['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ($plainText !== null) {
                $params['text'] = $plainText;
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
