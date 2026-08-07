<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Action;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SlackDriver extends Driver implements SupportsEphemeralMessages, SupportsHistory, SupportsInlineResponses, SupportsReactions, SupportsTyping
{
    public function handles(Request $request): bool
    {
        return $request->hasHeader('X-Slack-Signature');
    }

    public function verify(Request $request): bool
    {
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');

        if ($timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $signature = 'v0='.hash_hmac(
            'sha256',
            "v0:{$timestamp}:{$request->getContent()}",
            (string) ($this->config['signing_secret'] ?? ''),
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
     * @return iterable<int, Message|Action|Reaction|Command>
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
     * @return iterable<int, Message|Reaction>
     */
    protected function callbackEvents(array $payload): iterable
    {
        $event = (array) ($payload['event'] ?? []);
        $botUserId = (string) ($payload['authorizations'][0]['user_id'] ?? '');

        yield from match ($event['type'] ?? null) {
            'app_mention' => [$this->messageEvent($event, isMention: true)],
            'message' => $this->plainMessageEvents($event, $botUserId),
            'reaction_added' => [$this->reactionEvent($event)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $event
     * @return iterable<int, Message>
     */
    protected function plainMessageEvents(array $event, string $botUserId): iterable
    {
        if (isset($event['subtype']) || isset($event['bot_id'])) {
            return;
        }

        // The app_mention event covers messages that mention the bot; skip the duplicate.
        if ($botUserId !== '' && Str::contains((string) ($event['text'] ?? ''), "<@{$botUserId}>")) {
            return;
        }

        yield $this->messageEvent($event, isMention: false);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function messageEvent(array $event, bool $isMention): Message
    {
        $channel = (string) ($event['channel'] ?? '');
        $ts = (string) ($event['ts'] ?? '');

        return new Message(
            key: new ConversationKey($this->connection(), $channel, $event['thread_ts'] ?? ($ts !== '' ? $ts : null)),
            text: (string) ($event['text'] ?? ''),
            author: new Author(id: (string) ($event['user'] ?? ''), isBot: isset($event['bot_id'])),
            isMention: $isMention,
            isDirectMessage: ($event['channel_type'] ?? null) === 'im',
            id: "{$channel}:{$ts}",
            raw: $event,
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function reactionEvent(array $event): Reaction
    {
        $item = (array) ($event['item'] ?? []);

        return new Reaction(
            key: new ConversationKey($this->connection(), (string) ($item['channel'] ?? '')),
            emoji: (string) ($event['reaction'] ?? ''),
            author: new Author(id: (string) ($event['user'] ?? '')),
            messageId: $item['ts'] ?? null,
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
        $channel = (string) ($payload['channel']['id'] ?? '');
        $message = (array) ($payload['message'] ?? []);
        $author = $this->interactivityAuthor($payload);

        foreach ($payload['actions'] ?? [] as $action) {
            yield new Action(
                key: new ConversationKey($this->connection(), $channel, $message['thread_ts'] ?? $message['ts'] ?? null),
                actionId: (string) ($action['action_id'] ?? ''),
                author: $author,
                value: $action['value'] ?? null,
                messageId: $message['ts'] ?? null,
                id: null,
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
            key: new ConversationKey($this->connection(), (string) ($payload['channel_id'] ?? '')),
            command: Str::ltrim((string) $payload['command'], '/'),
            author: new Author(
                id: (string) ($payload['user_id'] ?? ''),
                username: $payload['user_name'] ?? null,
            ),
            text: (string) ($payload['text'] ?? ''),
            id: null,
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

    public function send(ConversationKey $key, Card|string $content): SentMessage
    {
        $result = $this->api('chat.postMessage', $this->payload($key->channel, $content) + array_filter([
            'thread_ts' => $key->thread,
        ]));

        return new SentMessage($key, (string) ($result['ts'] ?? ''), $result);
    }

    public function sendEphemeral(ConversationKey $key, Card|string $content, ?Author $to = null): SentMessage
    {
        if ($to === null) {
            return $this->send($key, $content);
        }

        $result = $this->api('chat.postEphemeral', $this->payload($key->channel, $content) + array_filter([
            'thread_ts' => $key->thread,
            'user' => $to->id,
        ]));

        return new SentMessage($key, (string) ($result['message_ts'] ?? ''), $result);
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        $result = $this->api('chat.update', $this->payload($message->key->channel, $content) + [
            'ts' => $message->id,
        ]);

        return new SentMessage($message->key, $message->id, $result);
    }

    public function typing(ConversationKey $key): void
    {
        if ($key->thread === null) {
            return;
        }

        $this->api('assistant.threads.setStatus', [
            'channel_id' => $key->channel,
            'thread_ts' => $key->thread,
            'status' => 'is thinking...',
        ]);
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ConversationKey $key, iterable $deltas): SentMessage
    {
        try {
            $stream = $this->api('chat.startStream', array_filter([
                'channel' => $key->channel,
                'thread_ts' => $key->thread,
            ]));
        } catch (Throwable) {
            return parent::stream($key, $deltas);
        }

        $ts = (string) ($stream['ts'] ?? '');
        $intervalMs = (int) config('converse.streaming.interval');
        $buffer = '';
        $lastAppend = microtime(true);

        foreach ($deltas as $delta) {
            $buffer .= $delta;

            if ($buffer === '' || (microtime(true) - $lastAppend) * 1000 < $intervalMs) {
                continue;
            }

            $this->api('chat.appendStream', ['channel' => $key->channel, 'ts' => $ts, 'markdown_text' => $buffer]);

            $buffer = '';
            $lastAppend = microtime(true);
        }

        $result = $this->api('chat.stopStream', array_filter([
            'channel' => $key->channel,
            'ts' => $ts,
            'markdown_text' => $buffer,
        ]));

        return new SentMessage($key, $ts, $result);
    }

    public function react(SentMessage $message, string $emoji): void
    {
        $this->api('reactions.add', [
            'channel' => $message->key->channel,
            'timestamp' => $message->id,
            'name' => Str::trim($emoji, ':'),
        ]);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(ConversationKey $key): iterable
    {
        $result = $key->thread !== null
            ? $this->api('conversations.replies', ['channel' => $key->channel, 'ts' => $key->thread])
            : $this->api('conversations.history', ['channel' => $key->channel]);

        foreach ($result['messages'] ?? [] as $message) {
            yield new Message(
                key: $key,
                text: (string) ($message['text'] ?? ''),
                author: new Author(id: (string) ($message['user'] ?? $message['bot_id'] ?? ''), isBot: isset($message['bot_id'])),
                id: $message['ts'] ?? null,
                raw: $message,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(string $channel, Card|string $content): array
    {
        $payload = $content instanceof Card
            ? (new BlockKitRenderer)->render($content)
            : ['text' => $content];

        return $payload + ['channel' => $channel];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params): array
    {
        $response = Http::withToken($this->token('bot_token'))
            ->asJson()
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
