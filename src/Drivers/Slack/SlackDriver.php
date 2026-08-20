<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Contracts\Drivers\ResolvesAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use Override;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Traversable;

class SlackDriver extends Driver implements ResolvesAttachments, SupportsAttachments, SupportsChannelInfo, SupportsDirectMessages, SupportsEphemeralMessages, SupportsHistory, SupportsInlineResponses, SupportsMessageDeletion, SupportsMessageEditing, SupportsReactions, SupportsTyping
{
    /** @var array<int, string> */
    protected const array IGNORED_SUBTYPES = [
        'message_replied',
        'tombstone',
        'ekm_access_denied',
        'channel_join',
        'channel_leave',
        'channel_topic',
        'channel_purpose',
        'channel_name',
        'channel_archive',
        'channel_unarchive',
        'group_join',
        'group_leave',
        'group_topic',
        'group_purpose',
        'group_name',
        'group_archive',
        'group_unarchive',
    ];

    protected ?string $botId = null;

    protected ?string $botUserId = null;

    protected ?string $appId = null;

    protected bool $botIdentityResolved = false;

    public function verify(Request $request): bool
    {
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $signingSecret = $this->config['signing_secret'] ?? null;

        if (! is_string($signingSecret) || $signingSecret === '' || $timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $signature = 'v0='.hash_hmac(
            'sha256',
            "v0:{$timestamp}:{$request->getContent()}",
            $signingSecret,
        );

        return hash_equals($signature, (string) $request->header('X-Slack-Signature'));
    }

    public function respond(Request $request): ?Response
    {
        if ($request->input('type') === 'url_verification') {
            return response()->json(['challenge' => $request->input('challenge')]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        if (isset($payload['payload']) && is_string($payload['payload'])) {
            $payload = (array) json_decode($payload['payload'], true);
        }

        if (isset($payload['command'])) {
            yield $this->commandEvent($payload);

            return;
        }

        if (($payload['type'] ?? null) === 'block_actions') {
            yield from $this->actionEvents($payload);

            return;
        }

        if (($payload['type'] ?? null) === 'event_callback') {
            yield from $this->callbackEvents($payload);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Reaction>
     */
    protected function callbackEvents(array $payload): iterable
    {
        $event = (array) ($payload['event'] ?? []);
        $botUserId = (string) ($payload['authorizations'][0]['user_id'] ?? '');
        $eventId = isset($payload['event_id']) ? (string) $payload['event_id'] : null;
        $appId = (string) ($payload['api_app_id'] ?? '');

        if ($botUserId !== '') {
            $this->botUserId = $botUserId;
        }

        if ($appId !== '') {
            $this->appId = $appId;
        }

        yield from match ($event['type'] ?? null) {
            'app_mention' => [$this->messageEvent($event, $botUserId, $eventId, isMention: true)],
            'message' => $this->plainMessageEvents($event, $botUserId, $eventId),
            'reaction_added' => [$this->reactionEvent($event)],
            'reaction_removed' => [$this->reactionEvent($event, added: false)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $event
     * @return iterable<int, Message|MessageUpdated|MessageDeleted>
     */
    protected function plainMessageEvents(array $event, string $botUserId, ?string $eventId): iterable
    {
        if (($event['subtype'] ?? null) === 'message_changed') {
            $message = (array) ($event['message'] ?? []);

            if (($event['channel'] ?? '') !== '' && ($message['ts'] ?? '') !== '') {
                yield $this->messageUpdatedEvent($event, $botUserId, $eventId);
            }

            return;
        }

        if (($event['subtype'] ?? null) === 'message_deleted') {
            $previous = (array) ($event['previous_message'] ?? []);

            if (($event['channel'] ?? '') !== '' && (($event['deleted_ts'] ?? $previous['ts'] ?? '') !== '')) {
                yield $this->messageDeletedEvent($event, $botUserId, $eventId);
            }

            return;
        }

        if (($event['hidden'] ?? false) === true || in_array($event['subtype'] ?? null, self::IGNORED_SUBTYPES, true)) {
            return;
        }

        yield $this->messageEvent(
            $event,
            $botUserId,
            $eventId,
            isMention: $botUserId !== '' && Str::contains((string) ($event['text'] ?? ''), "<@{$botUserId}>"),
        );
    }

    /** @param  array<string, mixed>  $event */
    protected function messageUpdatedEvent(array $event, string $botUserId, ?string $eventId): MessageUpdated
    {
        $message = (array) ($event['message'] ?? []);
        $previous = (array) ($event['previous_message'] ?? []);
        $channel = (string) ($event['channel'] ?? '');
        $thread = $message['thread_ts'] ?? $message['ts'] ?? null;
        $threadId = new ThreadId($this->connection(), $channel, $thread);
        $directMessage = ($event['channel_type'] ?? null) === 'im';

        return new MessageUpdated(
            $this->normalizeMessage($message, $threadId, $eventId, isDirectMessage: $directMessage, authorizedUserId: isset($message['user']) ? $botUserId : ''),
            $previous !== [] ? $this->normalizeMessage($previous, $threadId, isDirectMessage: $directMessage, authorizedUserId: isset($previous['user']) ? $botUserId : '') : null,
        );
    }

    /** @param  array<string, mixed>  $event */
    protected function messageDeletedEvent(array $event, string $botUserId, ?string $eventId): MessageDeleted
    {
        $previous = (array) ($event['previous_message'] ?? []);
        $messageId = (string) ($event['deleted_ts'] ?? $previous['ts'] ?? '');
        $channel = (string) ($event['channel'] ?? '');
        $thread = $previous['thread_ts'] ?? $previous['ts'] ?? ($messageId !== '' ? $messageId : null);
        $threadId = new ThreadId($this->connection(), $channel, $thread);
        $directMessage = ($event['channel_type'] ?? null) === 'im';
        $authorId = (string) ($previous['user'] ?? '');

        return new MessageDeleted(
            threadId: $threadId,
            messageId: $messageId,
            author: new Author($authorId, isCurrentBot: $authorId !== '' && $authorId === $botUserId),
            previous: $previous !== [] ? $this->normalizeMessage($previous, $threadId, isDirectMessage: $directMessage, authorizedUserId: isset($previous['user']) ? $botUserId : '') : null,
            deletedAt: $this->timestamp((string) ($event['event_ts'] ?? $event['ts'] ?? '')),
            id: $eventId,
            raw: $event,
            isDirectMessage: $directMessage,
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function messageEvent(array $event, string $botUserId, ?string $eventId, bool $isMention): Message
    {
        $channel = (string) ($event['channel'] ?? '');
        $ts = (string) ($event['ts'] ?? '');
        $threadId = new ThreadId($this->connection(), $channel, $event['thread_ts'] ?? ($ts !== '' ? $ts : null));

        return $this->normalizeMessage(
            $event,
            $threadId,
            $eventId,
            $isMention,
            ($event['channel_type'] ?? null) === 'im',
            isset($event['user']) ? $botUserId : '',
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function normalizeMessage(array $message, ThreadId $threadId, ?string $eventId = null, bool $isMention = false, bool $isDirectMessage = false, string $authorizedUserId = ''): Message
    {
        $ts = (string) ($message['ts'] ?? '');
        $userId = (string) ($message['user'] ?? $message['bot_id'] ?? '');
        $botId = (string) ($message['bot_id'] ?? '');
        $appId = (string) ($message['bot_profile']['app_id'] ?? $message['app_id'] ?? '');

        return new Message(
            threadId: $threadId,
            text: (string) ($message['text'] ?? ''),
            author: new Author(
                id: $userId,
                name: $message['username'] ?? null,
                isBot: $botId !== '',
                isCurrentBot: $this->isCurrentBot($userId, $botId, $appId, $authorizedUserId),
            ),
            isMention: $isMention,
            isDirectMessage: $isDirectMessage,
            id: $ts !== '' ? $ts : null,
            meta: ['raw' => $message],
            attachments: $this->attachments($message),
            eventId: $eventId,
            sentAt: $this->timestamp($ts),
            editedAt: $this->timestamp((string) ($message['edited']['ts'] ?? '')),
        );
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<int, Attachment>
     */
    protected function attachments(array $event): array
    {
        return collect((array) ($event['files'] ?? []))
            ->filter(fn (mixed $file): bool => is_array($file) && isset($file['url_private']))
            ->map(fn (array $file): Attachment => Attachment::fromConnection(
                connection: $this->connection(),
                reference: (string) $file['url_private'],
                name: $file['name'] ?? null,
                mimeType: $file['mimetype'] ?? null,
                size: isset($file['size']) ? (int) $file['size'] : null,
                width: isset($file['original_w']) ? (int) $file['original_w'] : null,
                height: isset($file['original_h']) ? (int) $file['original_h'] : null,
            ))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function reactionEvent(array $event, bool $added = true): Reaction
    {
        $item = (array) ($event['item'] ?? []);
        $ts = (string) ($item['ts'] ?? '');

        return new Reaction(
            threadId: new ThreadId($this->connection(), (string) ($item['channel'] ?? ''), $ts !== '' ? $ts : null),
            emoji: (string) ($event['reaction'] ?? ''),
            author: new Author(id: (string) ($event['user'] ?? '')),
            messageId: $ts !== '' ? $ts : null,
            added: $added,
            id: (string) ($event['event_ts'] ?? ''),
            raw: $event,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Action>
     */
    protected function actionEvents(array $payload): iterable
    {
        $container = (array) ($payload['container'] ?? []);
        $message = (array) ($payload['message'] ?? []);
        $channel = (string) ($payload['channel']['id'] ?? $container['channel_id'] ?? '');
        $messageId = $message['ts'] ?? $container['message_ts'] ?? null;
        $thread = $message['thread_ts'] ?? $container['thread_ts'] ?? $messageId;
        $author = $this->interactivityAuthor($payload);

        foreach ($payload['actions'] ?? [] as $action) {
            yield new Action(
                threadId: new ThreadId($this->connection(), $channel, $thread),
                actionId: (string) ($action['action_id'] ?? ''),
                author: $author,
                value: $action['value'] ?? $action['selected_option']['value'] ?? null,
                messageId: $messageId,
                id: isset($action['action_ts']) ? (string) $action['action_ts'] : null,
                raw: $payload,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function commandEvent(array $payload): Command
    {
        return new Command(
            threadId: new ThreadId($this->connection(), (string) ($payload['channel_id'] ?? '')),
            command: Str::ltrim((string) $payload['command'], '/'),
            author: new Author(
                id: (string) ($payload['user_id'] ?? ''),
                username: $payload['user_name'] ?? null,
            ),
            text: (string) ($payload['text'] ?? ''),
            id: isset($payload['trigger_id']) ? (string) $payload['trigger_id'] : null,
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function interactivityAuthor(array $payload): Author
    {
        $user = (array) ($payload['user'] ?? []);

        return new Author(
            id: (string) ($user['id'] ?? ''),
            name: $user['name'] ?? null,
            username: $user['username'] ?? null,
            raw: $user,
        );
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.postMessage', array_replace($this->payload($threadId->channel, $content), Arr::whereNotNull([
            'thread_ts' => $threadId->thread,
        ])));

        return new SentMessage($threadId, (string) ($result['ts'] ?? ''), $result);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        $result = $this->api('conversations.open', ['users' => $recipient]);
        $channel = (string) ($result['channel']['id'] ?? '');

        if ($channel === '') {
            throw new RuntimeException('Slack did not return a direct message channel.');
        }

        return new ThreadId($this->connection(), $channel);
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage
    {
        $result = $this->api('chat.postEphemeral', array_replace($this->payload($threadId->channel, $content), Arr::whereNotNull([
            'thread_ts' => $threadId->thread,
            'user' => $to->id,
        ])));

        return new SentMessage($threadId, (string) ($result['message_ts'] ?? ''), $result);
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        $files = [];

        foreach ($attachments as $attachment) {
            $files[] = $this->upload($attachment);
        }

        $result = $this->api('files.completeUploadExternal', Arr::whereNotNull([
            'files' => json_encode($files),
            'channel_id' => $threadId->channel,
            'thread_ts' => $threadId->thread,
            'initial_comment' => $content instanceof Card || (string) $content === '' ? null : (string) $content,
        ]), asForm: true);

        return $content instanceof Card
            ? $this->send($threadId, $content)
            : new SentMessage($threadId, $this->uploadedMessageTimestamp($result, $threadId->channel), $result);
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array
    {
        return ['url' => $reference, 'headers' => ['Authorization' => 'Bearer '.$this->token('bot_token')]];
    }

    /**
     * @return array{id: string, title: string}
     */
    protected function upload(Attachment $attachment): array
    {
        $contents = $attachment->contents();
        $name = $attachment->name ?? 'file';

        $ticket = $this->api('files.getUploadURLExternal', [
            'filename' => $name,
            'length' => strlen($contents),
        ], asForm: true);

        Http::timeout((int) config('converse.attachments.timeout'))
            ->attach('file', $contents, $name)
            ->post((string) ($ticket['upload_url'] ?? ''))
            ->throw();

        return ['id' => (string) ($ticket['file_id'] ?? ''), 'title' => $name];
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.update', array_replace($this->payload($message->threadId->channel, $content), [
            'ts' => $message->id,
        ]));

        return new SentMessage($message->threadId, $message->id, $result);
    }

    public function delete(SentMessage $message): void
    {
        $this->api('chat.delete', [
            'channel' => $message->threadId->channel,
            'ts' => $message->id,
        ]);
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        if ($threadId->thread === null) {
            return;
        }

        $this->api('assistant.threads.setStatus', [
            'channel_id' => $threadId->channel,
            'thread_ts' => $threadId->thread,
            'status' => $status ?? 'is thinking...',
        ]);
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    #[Override]
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        if ($threadId->thread === null || ! str_starts_with($threadId->channel, 'D')) {
            return parent::stream($threadId, $deltas);
        }

        try {
            $stream = $this->api('chat.startStream', [
                'channel' => $threadId->channel,
                'thread_ts' => $threadId->thread,
            ]);
        } catch (Throwable) {
            return parent::stream($threadId, $deltas);
        }

        $ts = (string) ($stream['ts'] ?? '');

        if ($ts === '') {
            return parent::stream($threadId, $deltas);
        }

        $intervalMs = (int) config('converse.streaming.interval');
        $buffer = '';
        $lastAppend = microtime(true);

        try {
            foreach ($deltas as $delta) {
                $buffer .= $delta;

                if ($buffer === '') {
                    continue;
                }

                if ((microtime(true) - $lastAppend) * 1000 < $intervalMs) {
                    continue;
                }

                $this->api('chat.appendStream', ['channel' => $threadId->channel, 'ts' => $ts, 'markdown_text' => $buffer]);

                $buffer = '';
                $lastAppend = microtime(true);
            }
        } catch (Throwable $exception) {
            try {
                $this->api('chat.stopStream', ['channel' => $threadId->channel, 'ts' => $ts]);
            } catch (Throwable) {
            }

            throw $exception;
        }

        $result = $this->api('chat.stopStream', array_filter([
            'channel' => $threadId->channel,
            'ts' => $ts,
            'markdown_text' => $buffer,
        ], fn (mixed $value): bool => $value !== ''));

        return new SentMessage($threadId, $ts, $result);
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->api('reactions.add', [
            'channel' => $message->threadId->channel,
            'timestamp' => $message->id,
            'name' => Emoji::shortcode($emoji),
        ]);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->api('reactions.remove', [
            'channel' => $message->threadId->channel,
            'timestamp' => $message->id,
            'name' => Emoji::shortcode($emoji),
        ]);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable
    {
        return $this->history($threadId, newestFirst: true);
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(ThreadId $threadId): iterable
    {
        return $this->history($threadId, newestFirst: false);
    }

    /**
     * @return iterable<int, Message>
     */
    protected function history(ThreadId $threadId, bool $newestFirst): iterable
    {
        $pagesNewestFirst = $threadId->thread === null;

        return $pagesNewestFirst === $newestFirst
            ? $this->historyPages($threadId)
            : array_reverse(iterator_to_array($this->historyPages($threadId), false));
    }

    /**
     * @return Traversable<int, Message>
     */
    protected function historyPages(ThreadId $threadId): Traversable
    {
        $method = $threadId->thread !== null ? 'conversations.replies' : 'conversations.history';
        $cursor = null;

        do {
            $result = $this->api($method, Arr::whereNotNull([
                'channel' => $threadId->channel,
                'ts' => $threadId->thread,
                'limit' => 200,
                'cursor' => $cursor,
            ]), asForm: true);

            foreach ((array) ($result['messages'] ?? []) as $message) {
                if (is_array($message)) {
                    yield $this->historyMessage($threadId, $message);
                }
            }

            $metadata = (array) ($result['response_metadata'] ?? []);
            $cursor = (string) ($metadata['next_cursor'] ?? '');
        } while ($cursor !== '');
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function historyMessage(ThreadId $threadId, array $message): Message
    {
        return $this->normalizeMessage($message, $threadId);
    }

    protected function isCurrentBot(string $userId, string $botId, string $appId, string $authorizedUserId = ''): bool
    {
        if ($authorizedUserId !== '') {
            return $userId === $authorizedUserId;
        }

        if ($appId !== '' && $appId === $this->appId) {
            return true;
        }

        $this->resolveBotIdentity();

        return ($userId !== '' && $userId === $this->botUserId)
            || ($botId !== '' && $botId === $this->botId)
            || ($appId !== '' && $appId === $this->appId);
    }

    protected function resolveBotIdentity(): void
    {
        if ($this->botIdentityResolved) {
            return;
        }

        $this->botIdentityResolved = true;
        $this->botId = (string) ($this->config['bot_id'] ?? '');

        try {
            $result = $this->api('auth.test', []);
            $this->botId = $this->botId !== '' ? $this->botId : (string) ($result['bot_id'] ?? '');
            $this->botUserId ??= (string) ($result['user_id'] ?? '');
            $this->appId ??= (string) ($result['app_id'] ?? '');
        } catch (Throwable) {
            return;
        }
    }

    protected function timestamp(string $timestamp): ?DateTimeImmutable
    {
        if ($timestamp === '') {
            return null;
        }

        [$seconds, $microseconds] = array_pad(explode('.', $timestamp, 2), 2, '0');
        $date = DateTimeImmutable::createFromFormat('U.u', $seconds.'.'.str_pad($microseconds, 6, '0'));

        return $date === false ? null : $date;
    }

    public function channelInfo(ChannelId $channelId): ChannelInfo
    {
        $result = $this->api('conversations.info', [
            'channel' => $channelId->channel,
            'include_num_members' => true,
        ], asForm: true);
        $channel = (array) ($result['channel'] ?? []);

        return new ChannelInfo(
            id: (string) ($channel['id'] ?? $channelId->channel),
            name: $channel['name'] ?? null,
            isDirectMessage: (bool) ($channel['is_im'] ?? false),
            memberCount: isset($channel['num_members']) ? (int) $channel['num_members'] : null,
            raw: $channel,
        );
    }

    #[Override]
    public function mention(Author|string $user): string
    {
        return '<@'.$this->userId($user).'>';
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(string $channel, Card|Markdown|string $content): array
    {
        $payload = match (true) {
            $content instanceof Card => BlockKitRenderer::render($content),
            $content instanceof Markdown => ['markdown_text' => $content->content],
            default => ['text' => $content],
        };
        unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);

        return array_replace($payload, ['channel' => $channel]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function uploadedMessageTimestamp(array $result, string $channel): string
    {
        $file = (array) ($result['files'][0] ?? []);
        $timestamp = $this->sharedMessageTimestamp($file, $channel);

        if ($timestamp !== null) {
            return $timestamp;
        }

        $fileId = (string) ($file['id'] ?? '');

        if ($fileId !== '') {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $file = (array) ($this->api('files.info', ['file' => $fileId], asForm: true)['file'] ?? []);
                $timestamp = $this->sharedMessageTimestamp($file, $channel);

                if ($timestamp !== null) {
                    return $timestamp;
                }

                if ($attempt < 2) {
                    usleep(100_000);
                }
            }
        }

        throw new RuntimeException('Slack did not return a message timestamp for the uploaded files.');
    }

    /**
     * @param  array<string, mixed>  $file
     */
    protected function sharedMessageTimestamp(array $file, string $channel): ?string
    {
        foreach (['public', 'private'] as $visibility) {
            $shares = $file['shares'][$visibility][$channel] ?? null;

            if (is_array($shares) && isset($shares[0]['ts'])) {
                return (string) $shares[0]['ts'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params, bool $asForm = false): array
    {
        $request = Http::withToken($this->token('bot_token'));

        $response = ($asForm ? $request->asForm() : $request->asJson())
            ->post("https://slack.com/api/{$method}", $params)
            ->throw()
            ->json();

        if (! is_array($response) || ($response['ok'] ?? false) !== true) {
            throw new RuntimeException(sprintf(
                'Slack API call [%s] failed: %s',
                $method,
                is_array($response) ? ($response['error'] ?? 'unknown error') : 'invalid response',
            ));
        }

        return $response;
    }
}
