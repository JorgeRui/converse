<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Closure;
use DateTimeImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsListening;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use Override;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Traversable;

class DiscordDriver extends Driver implements SupportsAttachments, SupportsChannelInfo, SupportsDirectMessages, SupportsHistory, SupportsInlineResponses, SupportsListening, SupportsMessageDeletion, SupportsReactions, SupportsTyping
{
    protected const int PING = 1;

    protected const int APPLICATION_COMMAND = 2;

    protected const int MESSAGE_COMPONENT = 3;

    protected const int PAGE = 100;

    protected const int MAX_CONTENT = 2000;

    protected const int THREAD_STARTER = 21;

    /** @var array<int, int> */
    protected const array PRIVATE_CHANNELS = [1, 3];

    protected ?string $pendingInteractionToken = null;

    protected ?ThreadId $pendingInteractionThreadId = null;

    public function verify(Request $request): bool
    {
        try {
            $signature = (string) hex2bin((string) $request->header('X-Signature-Ed25519'));
            $publicKey = (string) hex2bin((string) ($this->config['public_key'] ?? ''));

            if ($signature === '' || $publicKey === '') {
                return false;
            }

            return sodium_crypto_sign_verify_detached(
                $signature,
                $request->header('X-Signature-Timestamp').$request->getContent(),
                $publicKey,
            );
        } catch (Throwable) {
            return false;
        }
    }

    public function respond(Request $request): ?Response
    {
        return match ((int) $request->input('type')) {
            self::PING => response()->json(['type' => 1]),
            self::APPLICATION_COMMAND => response()->json(['type' => 5]),
            self::MESSAGE_COMPONENT => response()->json(['type' => 6]),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function commandEvent(array $payload): Command
    {
        return new Command(
            threadId: $this->threadId($payload),
            command: (string) ($payload['data']['name'] ?? ''),
            author: $this->author($payload),
            text: $this->commandOptionText((array) ($payload['data']['options'] ?? [])),
            id: (string) ($payload['id'] ?? ''),
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function actionEvent(array $payload): Action
    {
        [$actionId, $value] = array_pad(explode('|', (string) ($payload['data']['custom_id'] ?? ''), 2), 2, null);

        return new Action(
            threadId: $this->threadId($payload),
            actionId: (string) $actionId,
            author: $this->author($payload),
            value: $payload['data']['values'][0] ?? $value,
            messageId: isset($payload['message']['id']) ? (string) $payload['message']['id'] : null,
            id: (string) ($payload['id'] ?? ''),
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        $this->pendingInteractionToken = null;
        $this->pendingInteractionThreadId = null;

        if (isset($payload['t'])) {
            yield from $this->gatewayEvents($payload);

            return;
        }

        $type = (int) ($payload['type'] ?? 0);

        if ($type === self::APPLICATION_COMMAND) {
            $this->pendingInteractionToken = (string) ($payload['token'] ?? '');
            $this->pendingInteractionThreadId = $this->threadId($payload);

            yield $this->commandEvent($payload);
        }

        if ($type === self::MESSAGE_COMPONENT) {
            yield $this->actionEvent($payload);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Reaction>
     */
    protected function gatewayEvents(array $payload): iterable
    {
        $data = (array) ($payload['d'] ?? []);
        $threadId = new ThreadId($this->connection(), (string) ($data['channel_id'] ?? ''));
        $reaction = in_array($payload['t'], ['MESSAGE_REACTION_ADD', 'MESSAGE_REACTION_REMOVE'], true);
        $eventId = isset($payload['_converse_event_id'])
            ? (string) $payload['_converse_event_id']
            : (isset($payload['s']) ? (string) $payload['s'] : null);

        if ($payload['t'] === 'MESSAGE_UPDATE') {
            try {
                $remote = (array) $this->http()
                    ->get("channels/{$threadId->channel}/messages/{$data['id']}")
                    ->throw()
                    ->json();
            } catch (RequestException $exception) {
                if (in_array($exception->response->status(), [403, 404], true)) {
                    return;
                }

                throw $exception;
            }

            $data = array_replace($remote, $data);
        }

        $author = $reaction
            ? $this->author($data + ['user' => ['id' => $data['user_id'] ?? '']])
            : $this->author(['user' => (array) ($data['author'] ?? [])]);

        if ($author->isCurrentBot) {
            return;
        }

        if ($reaction) {
            yield new Reaction(
                threadId: $threadId,
                emoji: (string) ($data['emoji']['name'] ?? ''),
                author: $author,
                messageId: isset($data['message_id']) ? (string) $data['message_id'] : null,
                added: $payload['t'] === 'MESSAGE_REACTION_ADD',
                id: $eventId ?? "{$payload['t']}:{$data['message_id']}:{$author->id}:{$data['emoji']['name']}",
                raw: $data,
            );

            return;
        }

        yield $this->message(
            $threadId,
            $data,
            isMention: collect((array) ($data['mentions'] ?? []))
                ->contains(fn (mixed $user): bool => is_array($user) && (string) ($user['id'] ?? '') === (string) ($this->config['application_id'] ?? '')),
            isDirectMessage: ! isset($data['guild_id']),
            eventId: $eventId,
        );
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $payload = $this->payload($content);

        if ($this->pendingInteractionToken !== null && $this->pendingInteractionThreadId?->encode() === $threadId->encode()) {
            $application = (string) ($this->config['application_id'] ?? '');
            $token = $this->pendingInteractionToken;

            $this->pendingInteractionToken = null;
            $this->pendingInteractionThreadId = null;

            $result = $this->http()
                ->patch("webhooks/{$application}/{$token}/messages/@original", $payload)
                ->throw()
                ->json();
        } else {
            $result = $this->http()
                ->post("channels/{$threadId->channel}/messages", $payload)
                ->throw()
                ->json();
        }

        return new SentMessage($threadId, (string) ($result['id'] ?? ''), (array) $result);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        $result = (array) $this->http()
            ->post('users/@me/channels', ['recipient_id' => $recipient])
            ->throw()
            ->json();

        $channel = (string) ($result['id'] ?? '');

        if ($channel === '') {
            throw new RuntimeException('Discord did not return a direct message channel.');
        }

        return new ThreadId($this->connection(), $channel);
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        $request = $this->http();
        $payload = $this->payload($content);

        foreach ($attachments as $index => $attachment) {
            $name = $attachment->name ?? "file{$index}";
            $request = $request->attach("files[{$index}]", $attachment->contents(), $name);

            if (((int) ($payload['flags'] ?? 0) & ComponentRenderer::FLAG) !== 0) {
                $payload['components'][0]['components'][] = [
                    'type' => 13,
                    'file' => ['url' => "attachment://{$name}"],
                ];
            }
        }

        if ($this->pendingInteractionToken !== null && $this->pendingInteractionThreadId?->encode() === $threadId->encode()) {
            $application = (string) ($this->config['application_id'] ?? '');
            $token = $this->pendingInteractionToken;
            $this->pendingInteractionToken = null;
            $this->pendingInteractionThreadId = null;
            $method = 'patch';
            $endpoint = "webhooks/{$application}/{$token}/messages/@original";
        } else {
            $method = 'post';
            $endpoint = "channels/{$threadId->channel}/messages";
        }

        $result = $request
            ->{$method}($endpoint, [
                'payload_json' => (string) json_encode($payload),
            ])
            ->throw()
            ->json();

        return new SentMessage($threadId, (string) ($result['id'] ?? ''), (array) $result);
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array
    {
        return ['url' => $reference, 'headers' => []];
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<int, Attachment>
     */
    protected function attachments(array $message): array
    {
        return collect((array) ($message['attachments'] ?? []))
            ->filter(fn (mixed $file): bool => is_array($file) && isset($file['url']))
            ->map(fn (array $file): Attachment => Attachment::fromConnection(
                connection: $this->connection(),
                reference: (string) $file['url'],
                name: $file['filename'] ?? null,
                mimeType: $file['content_type'] ?? null,
                size: isset($file['size']) ? (int) $file['size'] : null,
                width: isset($file['width']) ? (int) $file['width'] : null,
                height: isset($file['height']) ? (int) $file['height'] : null,
            ))
            ->values()
            ->all();
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $payload = array_replace([
            'content' => null,
            'embeds' => [],
            'components' => [],
        ], $this->payload($content));

        if (((int) ($message->raw['flags'] ?? 0) & ComponentRenderer::FLAG) !== 0 && ! $content instanceof Card) {
            $payload = [
                'content' => null,
                'embeds' => [],
                'flags' => ComponentRenderer::FLAG,
                'components' => [[
                    'type' => 10,
                    'content' => (string) $content,
                ]],
            ];
        }

        $result = $this->http()
            ->patch("channels/{$message->threadId->channel}/messages/{$message->id}", $payload)
            ->throw()
            ->json();

        return new SentMessage($message->threadId, $message->id, (array) $result);
    }

    public function delete(SentMessage $message): void
    {
        $this->http()
            ->delete("channels/{$message->threadId->channel}/messages/{$message->id}")
            ->throw();
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->http()
            ->put("channels/{$message->threadId->channel}/messages/{$message->id}/reactions/".rawurlencode(Emoji::unicode($emoji)).'/@me')
            ->throw();
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->http()
            ->delete("channels/{$message->threadId->channel}/messages/{$message->id}/reactions/".rawurlencode(Emoji::unicode($emoji)).'/@me')
            ->throw();
    }

    public function listen(Closure $dispatch, ?int $seconds = null, bool $once = false): void
    {
        if (! class_exists(Connector::class)) {
            throw new RuntimeException('Listening for Discord events requires the [ratchet/pawl] package. Install it with [composer require ratchet/pawl].');
        }

        $loop = Loop::get();
        $gateway = new Gateway($this->token('bot_token'), (int) ($this->config['intents'] ?? Gateway::INTENTS));

        $connect = function () use (&$connect, $loop, $gateway, $dispatch, $once): void {
            $connector = new Connector($loop);

            $connector($gateway->url())->then(
                function (WebSocket $socket) use (&$connect, $loop, $gateway, $dispatch, $once): void {
                    $heartbeat = null;

                    $socket->on('message', function (mixed $message) use (&$heartbeat, $socket, $loop, $gateway, $dispatch, $once): void {
                        $frame = (array) json_decode((string) $message, true);

                        foreach ($gateway->receive($frame) as $send) {
                            $socket->send((string) json_encode($send));
                        }

                        if ($heartbeat === null && $gateway->interval > 0) {
                            $heartbeat = $loop->addPeriodicTimer($gateway->interval / 1000, function () use ($gateway, $socket): void {
                                if (! $gateway->heartbeatAcknowledged()) {
                                    $socket->close(4000);

                                    return;
                                }

                                $socket->send((string) json_encode($gateway->heartbeat()));
                            });
                        }

                        if ($gateway->reconnect) {
                            $socket->close(4000);

                            return;
                        }

                        if ($gateway->dispatchable($frame)) {
                            $frame['_converse_event_id'] = $gateway->eventId($frame);
                            $dispatch($frame);

                            if ($once) {
                                $loop->stop();
                            }
                        }
                    });

                    $socket->on('close', function () use (&$connect, &$heartbeat, $loop): void {
                        if ($heartbeat !== null) {
                            $loop->cancelTimer($heartbeat);
                        }

                        $loop->addTimer(1, $connect);
                    });
                },
                fn (): TimerInterface => $loop->addTimer(5, $connect),
            );
        };

        $connect();

        if ($seconds !== null) {
            $loop->addTimer($seconds, $loop->stop(...));
        }

        $loop->run();
    }

    public function typing(ThreadId $threadId): void
    {
        $this->http()->post("channels/{$threadId->channel}/typing")->throw();
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable
    {
        return $this->historyPages($threadId);
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(ThreadId $threadId): iterable
    {
        return array_reverse(iterator_to_array($this->historyPages($threadId), false));
    }

    /**
     * @return Traversable<int, Message>
     */
    protected function historyPages(ThreadId $threadId): Traversable
    {
        $before = null;

        do {
            $result = (array) $this->http()
                ->get("channels/{$threadId->channel}/messages", array_filter([
                    'limit' => self::PAGE,
                    'before' => $before,
                ], fn (mixed $value): bool => $value !== null))
                ->throw()
                ->json();

            foreach ($result as $message) {
                if (is_array($message)) {
                    yield $this->message($threadId, $message);
                }
            }

            $oldest = end($result);
            $next = is_array($oldest) ? (string) ($oldest['id'] ?? '') : '';

            if (count($result) < self::PAGE || $next === '' || $next === $before) {
                break;
            }

            $before = $next;
        } while (true);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function message(ThreadId $threadId, array $message, bool $isMention = false, bool $isDirectMessage = false, ?string $eventId = null): Message
    {
        if ((int) ($message['type'] ?? 0) === self::THREAD_STARTER && is_array($message['referenced_message'] ?? null)) {
            $message = $message['referenced_message'];
        }

        return new Message(
            threadId: $threadId,
            text: $this->messageText($message),
            author: $this->author(['user' => (array) ($message['author'] ?? [])]),
            isMention: $isMention,
            isDirectMessage: $isDirectMessage,
            id: $message['id'] ?? null,
            raw: $message,
            attachments: $this->attachments($message),
            eventId: $eventId,
            sentAt: $this->timestamp($message['timestamp'] ?? null),
            editedAt: $this->timestamp($message['edited_timestamp'] ?? null),
        );
    }

    public function channelInfo(ChannelId $channelId): ChannelInfo
    {
        $channel = (array) $this->http()
            ->get("channels/{$channelId->channel}")
            ->throw()
            ->json();

        return new ChannelInfo(
            id: (string) ($channel['id'] ?? $channelId->channel),
            name: $channel['name'] ?? null,
            isDirectMessage: in_array((int) ($channel['type'] ?? -1), self::PRIVATE_CHANNELS, true),
            memberCount: isset($channel['member_count']) ? (int) $channel['member_count'] : null,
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
    protected function payload(Card|Markdown|string $content): array
    {
        if ($content instanceof Card) {
            return ComponentRenderer::render($content);
        }

        $text = (string) $content;

        return ['content' => Str::length($text) > self::MAX_CONTENT ? Str::limit($text, self::MAX_CONTENT - 3) : $text];
    }

    /** @param array<string, mixed> $message */
    protected function messageText(array $message): string
    {
        $content = (string) ($message['content'] ?? '');

        if ($content !== '') {
            return $content;
        }

        $componentText = collect((array) ($message['components'] ?? []))
            ->flatMap(self::componentText(...))
            ->filter()
            ->implode("\n\n");

        if ($componentText !== '') {
            return $componentText;
        }

        $embed = (array) ($message['embeds'][0] ?? []);
        $fields = collect((array) ($embed['fields'] ?? []))
            ->map(fn (array $field): string => ($field['name'] ?? '').': '.($field['value'] ?? ''));

        return collect([$embed['title'] ?? null, $embed['description'] ?? null])
            ->merge($fields)
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->implode("\n\n");
    }

    /**
     * @param  array<string, mixed>  $component
     * @return array<int, string>
     */
    protected static function componentText(array $component): array
    {
        $text = isset($component['content']) && is_string($component['content']) ? [$component['content']] : [];

        foreach ((array) ($component['components'] ?? []) as $child) {
            if (is_array($child)) {
                array_push($text, ...self::componentText($child));
            }
        }

        return $text;
    }

    /**
     * @param  array<int, array<string, mixed>>  $options
     */
    protected function commandOptionText(array $options): string
    {
        $parts = [];

        foreach ($options as $option) {
            if (in_array((int) ($option['type'] ?? 0), [1, 2], true)) {
                $name = (string) ($option['name'] ?? '');

                if ($name !== '') {
                    $parts[] = $name;
                }

                $nested = $this->commandOptionText((array) ($option['options'] ?? []));

                if ($nested !== '') {
                    $parts[] = $nested;
                }

                continue;
            }

            if (! array_key_exists('value', $option)) {
                continue;
            }

            $parts[] = is_bool($option['value'])
                ? ($option['value'] ? 'true' : 'false')
                : (string) $option['value'];
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function threadId(array $payload): ThreadId
    {
        return new ThreadId($this->connection(), (string) ($payload['channel_id'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function author(array $payload): Author
    {
        $user = (array) ($payload['member']['user'] ?? $payload['user'] ?? []);

        return new Author(
            id: (string) ($user['id'] ?? ''),
            name: $user['global_name'] ?? null,
            username: $user['username'] ?? null,
            isBot: (bool) ($user['bot'] ?? false),
            raw: $user,
            isCurrentBot: (string) ($user['id'] ?? '') === (string) ($this->config['application_id'] ?? ''),
        );
    }

    protected function timestamp(mixed $timestamp): ?DateTimeImmutable
    {
        if (! is_string($timestamp) || $timestamp === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($timestamp);
        } catch (Throwable) {
            return null;
        }
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl('https://discord.com/api/v10')
            ->withHeaders(['Authorization' => 'Bot '.$this->token('bot_token')])
            ->asJson();
    }
}
