<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ChannelInfo;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;
use Symfony\Component\HttpFoundation\Response;

class SlackDriver extends Driver implements SupportsCreateAttachments, SupportsCreateDirectMessages, SupportsCreateEphemeralMessages, SupportsCreateInlineResponses, SupportsCreateReactions, SupportsDeleteMessages, SupportsDeleteReactions, SupportsFindChannels, SupportsFindUsers, SupportsGetAttachments, SupportsGetChannels, SupportsGetUsers, SupportsListMessages, SupportsUpdateMessages, SupportsUpdateStatuses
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

    /** @var array<int, string> */
    protected const array FILE_HOSTS = ['files.slack.com', 'enterprise.slack.com', '*.enterprise.slack.com'];

    /** @var array<int, string> */
    protected const array UPLOAD_HOSTS = ['files.slack.com', '*.slack.com'];

    /** @var array<int, string> */
    protected const array IGNORED_FILE_MODES = ['tombstone', 'hidden_by_limit'];

    protected const int PER_PAGE = 200;

    protected string $botId = '';

    protected string $botUserId = '';

    protected string $appId = '';

    protected bool $botIdentityResolved = false;

    public function verify(Request $request): bool
    {
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $secret = $this->token('webhook_secret');

        if ($secret === '' || $timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $signature = 'v0='.hash_hmac(
            'sha256',
            "v0:{$timestamp}:{$request->getContent()}",
            $secret,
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
        $botUserId = (string) data_get($payload, 'authorizations.0.user_id', '');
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
        $userId = (string) ($previous['user'] ?? '');

        return new MessageDeleted(
            threadId: $threadId,
            messageId: $messageId,
            user: new User($userId, isSelf: $userId !== '' && $userId === $botUserId),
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
        $appId = (string) (data_get($message, 'bot_profile.app_id') ?? $message['app_id'] ?? '');

        return new Message(
            threadId: $threadId,
            text: (string) ($message['text'] ?? ''),
            user: new User(
                id: $userId,
                name: $message['username'] ?? null,
                isBot: $botId !== '',
                isSelf: $this->isSelf($userId, $botId, $appId, $authorizedUserId),
            ),
            sentAt: $this->timestamp($ts),
            isMention: $isMention,
            isDirectMessage: $isDirectMessage,
            id: $ts !== '' ? $ts : null,
            meta: ['raw' => $message],
            eventId: $eventId,
            editedAt: $this->editedAt($message),
            attachments: $this->attachments($message),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<int, Attachment>
     */
    protected function attachments(array $message): array
    {
        return collect((array) ($message['files'] ?? []))
            ->filter(fn (mixed $file): bool => is_array($file)
                && ($file['url_private'] ?? '') !== ''
                && ! in_array($file['mode'] ?? null, self::IGNORED_FILE_MODES, true))
            ->map(fn (array $file): Attachment => new Attachment(
                type: AttachmentType::fromMimeType($mimeType = (string) ($file['mimetype'] ?? Attachment::DEFAULT_MIME_TYPE)),
                mimeType: $mimeType,
                name: $file['name'] ?? null,
                size: isset($file['size']) ? (int) $file['size'] : null,
                id: (string) ($file['id'] ?? '') ?: null,
                url: (string) $file['url_private'],
            ))
            ->values()
            ->all();
    }

    public function download(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $url = (string) $attachment->url;

        if (! $this->trusted($url, self::FILE_HOSTS)) {
            throw new AttachmentException('Refusing to download a Slack attachment from an untrusted host.');
        }

        $response = $this->request($url, ['Authorization' => 'Bearer '.$this->token('bot_token')], $maxBytes, $timeout);

        if (Str::contains(Str::lower((string) $response->header('Content-Type')), 'text/html')) {
            throw new AttachmentException('Slack returned a sign-in page instead of file bytes. Add the [files:read] scope and reinstall the app.');
        }

        return $this->read($response, $maxBytes);
    }

    public function sendAttachment(ThreadId $threadId, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $contents = $attachment->contents();
        $name = $attachment->label();

        $upload = $this->api('files.getUploadURLExternal', [
            'filename' => $name,
            'length' => strlen($contents),
        ], asForm: true);

        $uploadUrl = (string) ($upload['upload_url'] ?? '');

        if (! $this->trusted($uploadUrl, self::UPLOAD_HOSTS)) {
            throw new AttachmentException('Slack returned an untrusted attachment upload URL.');
        }

        Http::setHandler($this->handler())
            ->timeout((int) config('converse.attachments.timeout'))
            ->attach('file', $contents, $name)
            ->post($uploadUrl)
            ->throw();

        $result = $this->api('files.completeUploadExternal', Arr::whereNotNull([
            'files' => [['id' => (string) ($upload['file_id'] ?? ''), 'title' => $name]],
            'channel_id' => $threadId->channel,
            'thread_ts' => $threadId->thread,
            'initial_comment' => $caption === null ? null : $this->caption($caption),
        ]));

        return new SentMessage($threadId, $this->sharedTimestamp($result, $threadId), $result);
    }

    protected function caption(Card|Markdown|string $caption): string
    {
        return match (true) {
            $caption instanceof Card => BlockKitRenderer::escape($caption->fallbackText()),
            $caption instanceof Markdown => $caption->content,
            default => BlockKitRenderer::escape($caption),
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function sharedTimestamp(array $result, ThreadId $threadId): string
    {
        $shares = (array) data_get($result, 'files.0.shares', []);

        $timestamp = (string) (data_get($shares, "public.{$threadId->channel}.0.ts")
            ?? data_get($shares, "private.{$threadId->channel}.0.ts")
            ?? '');

        return $timestamp !== '' ? $timestamp : (string) data_get($result, 'files.0.id', '');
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
            user: new User(id: (string) ($event['user'] ?? '')),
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
        $user = $this->interactivityUser($payload);

        foreach ($payload['actions'] ?? [] as $action) {
            yield new Action(
                threadId: new ThreadId($this->connection(), $channel, $thread),
                actionId: (string) ($action['action_id'] ?? ''),
                user: $user,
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
            user: new User(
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
    protected function interactivityUser(array $payload): User
    {
        $user = (array) ($payload['user'] ?? []);

        return new User(
            id: (string) ($user['id'] ?? ''),
            name: $user['name'] ?? null,
            username: $user['username'] ?? null,
        );
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.postMessage', array_replace($this->payload($threadId, $content), Arr::whereNotNull([
            'thread_ts' => $threadId->thread,
        ])));

        return new SentMessage($threadId, (string) ($result['ts'] ?? ''), $result);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        $result = $this->api('conversations.open', ['users' => $recipient]);
        $channel = (string) data_get($result, 'channel.id', '');

        if ($channel === '') {
            throw new DriverException('Unable to resolve a Slack direct message channel.');
        }

        return new ThreadId($this->connection(), $channel);
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, User $to): SentMessage
    {
        $result = $this->api('chat.postEphemeral', array_replace($this->payload($threadId, $content), Arr::whereNotNull([
            'thread_ts' => $threadId->thread,
            'user' => $to->id,
        ])));

        return new SentMessage($threadId, (string) ($result['message_ts'] ?? ''), $result);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.update', array_replace($this->payload($message->threadId, $content), [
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
    public function messages(ThreadId $threadId, ?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? self::MAX_MESSAGES : max(1, min($limit, self::MAX_MESSAGES));

        if ($threadId->thread === null) {
            return LazyCollection::make(fn (): Generator => $this->historyPages($threadId, $cursor, $limit));
        }

        return LazyCollection::make(fn (): Generator => $this->reversedTail(
            $this->historyPages($threadId, $cursor, self::MAX_MESSAGES),
            $limit,
        ));
    }

    /**
     * @return Generator<int, Message>
     */
    protected function historyPages(ThreadId $threadId, ?string $latest, int $limit): Generator
    {
        $method = $threadId->thread !== null ? 'conversations.replies' : 'conversations.history';
        $remaining = $limit;
        $cursor = null;

        while ($remaining > 0) {
            $result = $this->api($method, Arr::whereNotNull([
                'channel' => $threadId->channel,
                'ts' => $threadId->thread,
                'latest' => $latest,
                'limit' => min($remaining, self::PER_PAGE),
                'cursor' => $cursor,
            ]), asForm: true);

            foreach ((array) ($result['messages'] ?? []) as $message) {
                if (is_array($message)) {
                    $remaining--;

                    yield $this->normalizeMessage($message, $threadId);
                }
            }

            $cursor = (string) data_get($result, 'response_metadata.next_cursor', '');

            if ($cursor === '') {
                return;
            }
        }
    }

    /**
     * @param  Generator<int, Message>  $messages
     * @return Generator<int, Message>
     */
    protected function reversedTail(Generator $messages, int $limit): Generator
    {
        $tail = [];

        foreach ($messages as $message) {
            $tail[] = $message;

            if (count($tail) > $limit) {
                array_shift($tail);
            }
        }

        yield from array_reverse($tail);
    }

    protected function isSelf(string $userId, string $botId, string $appId, string $authorizedUserId): bool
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

        $this->botId = (string) ($this->config['bot_id'] ?? '');

        try {
            $result = $this->api('auth.test', []);
        } catch (HttpClientException|ConverseException $exception) {
            report($exception);

            return;
        }

        $this->botIdentityResolved = true;
        $this->botId = $this->botId !== '' ? $this->botId : (string) ($result['bot_id'] ?? '');
        $this->botUserId = $this->botUserId !== '' ? $this->botUserId : (string) ($result['user_id'] ?? '');
        $this->appId = $this->appId !== '' ? $this->appId : (string) ($result['app_id'] ?? '');
    }

    protected function timestamp(string $timestamp): CarbonImmutable
    {
        [$seconds, $microseconds] = array_pad(explode('.', $timestamp, 2), 2, '0');

        return CarbonImmutable::createFromTimestamp((int) $seconds, 'UTC')
            ->addMicroseconds((int) str_pad($microseconds, 6, '0'));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function editedAt(array $message): ?CarbonImmutable
    {
        $timestamp = (string) data_get($message, 'edited.ts', '');

        return $timestamp === '' ? null : $this->timestamp($timestamp);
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

    public function findChannel(string $name): ?ChannelId
    {
        $name = ltrim($name, '#@');

        try {
            return $this->channelNamed($name, 'public_channel,private_channel');
        } catch (DriverException $driverException) {
            if (! str_contains($driverException->getMessage(), 'missing_scope')) {
                throw $driverException;
            }

            return $this->channelNamed($name, 'public_channel');
        }
    }

    protected function channelNamed(string $name, string $types): ?ChannelId
    {
        $cursor = '';
        $seen = [];

        do {
            $result = $this->api('conversations.list', Arr::whereNotNull([
                'exclude_archived' => true,
                'limit' => self::PER_PAGE,
                'types' => $types,
                'cursor' => $cursor === '' ? null : $cursor,
            ]), asForm: true);

            foreach ((array) ($result['channels'] ?? []) as $channel) {
                if (is_array($channel) && ($channel['name'] ?? null) === $name && ($channel['id'] ?? '') !== '') {
                    return new ChannelId($this->connection(), (string) $channel['id']);
                }
            }

            $seen[$cursor] = true;
            $cursor = (string) data_get($result, 'response_metadata.next_cursor', '');
        } while ($cursor !== '' && ! isset($seen[$cursor]));

        return null;
    }

    public function findUser(string $username): ?User
    {
        $username = ltrim($username, '@');
        $cursor = '';
        $seen = [];
        $displayNamed = [];

        do {
            $result = $this->api('users.list', Arr::whereNotNull([
                'limit' => self::PER_PAGE,
                'cursor' => $cursor === '' ? null : $cursor,
            ]), asForm: true);

            foreach ((array) ($result['members'] ?? []) as $member) {
                if (! is_array($member) || ($member['id'] ?? '') === '' || ($member['deleted'] ?? false) === true) {
                    continue;
                }

                if (($member['name'] ?? null) === $username) {
                    return $this->member($member);
                }

                if (data_get($member, 'profile.display_name') === $username) {
                    $displayNamed[] = $member;
                }
            }

            $seen[$cursor] = true;
            $cursor = (string) data_get($result, 'response_metadata.next_cursor', '');
        } while ($cursor !== '' && ! isset($seen[$cursor]));

        return count($displayNamed) === 1 ? $this->member($displayNamed[0]) : null;
    }

    /**
     * @param  array<string, mixed>  $member
     */
    protected function member(array $member): User
    {
        return new User(
            id: (string) $member['id'],
            name: (string) (data_get($member, 'profile.display_name') ?: ($member['real_name'] ?? null)) ?: null,
            username: $member['name'] ?? null,
            isBot: (bool) ($member['is_bot'] ?? false),
        );
    }

    public function mention(User|string $user): string
    {
        return '<@'.$this->userId($user).'>';
    }

    public function userInfo(string $id): ?User
    {
        $coordinator = app(ThreadCoordinator::class);
        $store = $coordinator->store();
        $key = $coordinator->cacheKey('user-info', $this->connection(), $id);
        $cached = $store->get($key);

        if ($cached !== null) {
            return is_array($cached) ? User::fromStoredArray($cached) : null;
        }

        $result = rescue(fn (): array => $this->api('users.info', ['user' => $id], asForm: true), [], report: false);
        $user = (array) ($result['user'] ?? []);

        if ($user === []) {
            $store->put($key, false, 300);

            return null;
        }

        $profile = (array) ($user['profile'] ?? []);

        $resolved = new User(
            id: (string) ($user['id'] ?? $id),
            name: ($profile['display_name'] ?? '') !== '' ? $profile['display_name'] : ($user['real_name'] ?? null),
            username: $user['name'] ?? null,
            isBot: (bool) ($user['is_bot'] ?? false),
        );

        $store->put($key, $resolved->toArray(), 3600);

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(ThreadId $threadId, Card|Markdown|string $content): array
    {
        $payload = match (true) {
            $content instanceof Card => $this->forThread($threadId, fn (): array => BlockKitRenderer::render($content)),
            $content instanceof Markdown => ['markdown_text' => $content->content],
            default => ['text' => BlockKitRenderer::escape($content)],
        };
        unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);

        return array_replace($payload, ['channel' => $threadId->channel]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params, bool $asForm = false): array
    {
        $request = Http::withToken($this->token('bot_token'))
            ->setHandler($this->handler());

        $response = ($asForm ? $request->asForm() : $request->asJson())
            ->post("https://slack.com/api/{$method}", $params)
            ->throw()
            ->json();

        if (! is_array($response) || ($response['ok'] ?? false) !== true) {
            throw new DriverException(sprintf(
                'Slack API call [%s] failed with error [%s].',
                $method,
                is_array($response) ? ($response['error'] ?? 'unknown error') : 'invalid response',
            ));
        }

        return $response;
    }
}
