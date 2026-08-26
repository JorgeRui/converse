<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use DateTimeImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsTemplates;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppDriver extends Driver implements SupportsDirectMessages, SupportsInlineResponses, SupportsReactions, SupportsReadReceipts, SupportsTemplates, SupportsTyping
{
    public function verify(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $token = $this->token('webhook_secret');

            return $this->query($request, 'hub.mode') === 'subscribe'
                && $token !== ''
                && hash_equals($token, $this->query($request, 'hub.verify_token'));
        }

        $secret = $this->token('app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');

        return $secret !== ''
            && $signature !== ''
            && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    public function respond(Request $request): ?Response
    {
        return $request->isMethod('GET')
            ? response($this->query($request, 'hub.challenge'))
            : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change)) {
                    continue;
                }

                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = (array) ($change['value'] ?? []);

                if ((string) ($value['metadata']['phone_number_id'] ?? '') !== $this->token('phone_number_id')) {
                    continue;
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    if (! is_array($message)) {
                        continue;
                    }

                    $contact = collect((array) ($value['contacts'] ?? []))->first(
                        fn (mixed $contact): bool => is_array($contact) && ($contact['wa_id'] ?? null) === ($message['from'] ?? null),
                    );

                    yield from $this->messageEvents($message, is_array($contact) ? $contact : []);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $contact
     * @return iterable<int, Message|Action|Reaction>
     */
    protected function messageEvents(array $message, array $contact): iterable
    {
        $from = (string) ($message['from'] ?? '');
        $id = (string) ($message['id'] ?? '');
        $type = (string) ($message['type'] ?? '');

        if ($from === '' || $id === '' || $type === '') {
            return;
        }

        $author = new Author($from, name: $contact['profile']['name'] ?? $from, raw: $contact);
        $threadId = new ThreadId($this->connection(), $from);

        if ($type === 'reaction' && is_array($message['reaction'] ?? null)) {
            $emoji = (string) ($message['reaction']['emoji'] ?? '');
            $messageId = (string) ($message['reaction']['message_id'] ?? '');

            if ($messageId === '') {
                return;
            }

            yield new Reaction(
                $threadId,
                $emoji,
                $author,
                messageId: $messageId,
                added: $emoji !== '',
                id: implode(':', [
                    $id,
                    (string) ($message['timestamp'] ?? ''),
                    $emoji === '' ? 'removed' : $emoji,
                ]),
                raw: $message,
                isDirectMessage: true,
            );

            return;
        }

        if ($type === 'interactive' && is_array($message['interactive'] ?? null)) {
            $reply = (array) ($message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? []);
            $replyId = (string) ($reply['id'] ?? '');

            if ($replyId !== '') {
                yield $this->action($threadId, $author, $message, $replyId, (string) ($reply['title'] ?? ''));
            }

            return;
        }

        if ($type === 'button' && is_array($message['button'] ?? null)) {
            $payload = (string) ($message['button']['payload'] ?? '');

            if ($payload !== '') {
                yield $this->action($threadId, $author, $message, $payload, (string) ($message['button']['text'] ?? ''));
            }

            return;
        }

        $text = $this->text($message);

        if ($text === null) {
            return;
        }

        yield new Message(
            $threadId,
            $text,
            $author,
            isDirectMessage: true,
            id: $id,
            meta: ['raw' => $message],
            eventId: $id,
            sentAt: isset($message['timestamp']) ? new DateTimeImmutable('@'.(int) $message['timestamp']) : null,
        );
    }

    /** @param  array<string, mixed>  $message */
    protected function action(ThreadId $threadId, Author $author, array $message, string $id, string $fallback): Action
    {
        $segments = explode('|', $id, 2);

        $actionId = $segments[0];
        $value = $segments[1] ?? null;

        return new Action(
            $threadId,
            $actionId,
            $author,
            value: $value ?? $fallback,
            messageId: isset($message['context']['id']) ? (string) $message['context']['id'] : null,
            id: (string) ($message['id'] ?? ''),
            raw: $message,
            isDirectMessage: true,
        );
    }

    /** @param  array<string, mixed>  $message */
    protected function text(array $message): ?string
    {
        return match ((string) ($message['type'] ?? '')) {
            'text' => (string) ($message['text']['body'] ?? ''),
            'image' => (string) ($message['image']['caption'] ?? '[Image]'),
            'document' => (string) ($message['document']['caption'] ?? '[Document: '.($message['document']['filename'] ?? 'file').']'),
            'audio' => ($message['audio']['voice'] ?? false) === true ? '[Voice message]' : '[Audio message]',
            'video' => (string) ($message['video']['caption'] ?? '[Video]'),
            'sticker' => '[Sticker]',
            'location' => $this->location($message),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $message */
    protected function location(array $message): string
    {
        $location = (array) ($message['location'] ?? []);
        $latitude = (string) ($location['latitude'] ?? '');
        $longitude = (string) ($location['longitude'] ?? '');

        return implode("\n", array_filter([
            $location['name'] ?? null,
            $location['address'] ?? null,
            $latitude === '' || $longitude === '' ? null : "https://maps.google.com/?q={$latitude},{$longitude}",
        ], fn (mixed $value): bool => is_string($value) && $value !== '')) ?: '[Location]';
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $payload = $this->payload($content);

        if (($payload['type'] ?? null) !== 'text') {
            return $this->sendPayload($threadId, $payload);
        }

        $body = (string) ($payload['text']['body'] ?? '');

        do {
            $chunk = mb_substr($body, 0, 4096);
            $body = mb_substr($body, 4096);
            $payload['text']['body'] = $chunk;
            $sent = $this->sendPayload($threadId, $payload);
        } while ($body !== '');

        return $sent;
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId($this->connection(), $recipient);
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplate(ThreadId $threadId, string $name, string $language, array $components = []): SentMessage
    {
        return $this->sendPayload($threadId, [
            'type' => 'template',
            'template' => Arr::whereNotNull([
                'name' => $name,
                'language' => ['code' => $language],
                'components' => $components === [] ? null : $components,
            ]),
        ]);
    }

    public function markAsRead(string $messageId): void
    {
        $this->http()->post($this->token('phone_number_id').'/messages', [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ])->throw();
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        if ($messageId === null || $messageId === '') {
            return;
        }

        $this->http()->post($this->token('phone_number_id').'/messages', [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ])->throw();
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->sendPayload($message->threadId, [
            'type' => 'reaction',
            'reaction' => ['message_id' => $message->id, 'emoji' => Emoji::unicode($emoji)],
        ]);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->sendPayload($message->threadId, [
            'type' => 'reaction',
            'reaction' => ['message_id' => $message->id, 'emoji' => ''],
        ]);
    }

    /** @return array<string, mixed> */
    protected function payload(Card|Markdown|string $content): array
    {
        return $content instanceof Card
            ? CardRenderer::render($content)
            : ['type' => 'text', 'text' => [
                'preview_url' => false,
                'body' => $content instanceof Markdown ? MarkdownRenderer::render($content->content) : $content,
            ]];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function sendPayload(ThreadId $threadId, array $payload): SentMessage
    {
        $result = (array) $this->http()->post($this->token('phone_number_id').'/messages', [
            ...$payload,
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $threadId->channel,
        ])->throw()->json();
        $id = (string) ($result['messages'][0]['id'] ?? '');

        if ($id === '' && ($payload['type'] ?? null) !== 'reaction') {
            throw new RuntimeException('Unable to resolve a WhatsApp message ID.');
        }

        return new SentMessage($threadId, $id, $result);
    }

    protected function http(): PendingRequest
    {
        $version = (string) ($this->config['api_version'] ?? 'v25.0');
        $baseUrl = rtrim((string) ($this->config['api_url'] ?? 'https://graph.facebook.com'), '/');

        return Http::baseUrl("{$baseUrl}/{$version}")
            ->setHandler($this->handler())
            ->withToken($this->token('access_token'))
            ->asJson();
    }

    protected function query(Request $request, string $key): string
    {
        return (string) ($request->query($key) ?? $request->query(str_replace('.', '_', $key)));
    }
}
