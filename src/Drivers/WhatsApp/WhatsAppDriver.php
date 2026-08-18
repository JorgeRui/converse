<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use DateTimeImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\AttachmentType;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsTemplates;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppDriver extends Driver implements SupportsAttachments, SupportsDirectMessages, SupportsInlineResponses, SupportsReactions, SupportsReadReceipts, SupportsTemplates, SupportsTyping
{
    public function verify(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $token = $this->token('verify_token');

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
            foreach ((array) ($entry['changes'] ?? []) as $change) {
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
        $author = new Author($from, name: $contact['profile']['name'] ?? $from, raw: $contact);
        $threadId = new ThreadId($this->connection(), $from);
        $type = (string) ($message['type'] ?? '');

        if ($type === 'reaction' && is_array($message['reaction'] ?? null)) {
            $emoji = (string) ($message['reaction']['emoji'] ?? '');

            yield new Reaction(
                $threadId,
                $emoji,
                $author,
                messageId: (string) ($message['reaction']['message_id'] ?? ''),
                added: $emoji !== '',
                id: implode(':', [
                    (string) ($message['id'] ?? ''),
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

            if ($reply !== []) {
                yield $this->action($threadId, $author, $message, (string) ($reply['id'] ?? ''), (string) ($reply['title'] ?? ''));
            }

            return;
        }

        if ($type === 'button' && is_array($message['button'] ?? null)) {
            yield $this->action($threadId, $author, $message, (string) ($message['button']['payload'] ?? ''), (string) ($message['button']['text'] ?? ''));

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
            id: (string) ($message['id'] ?? ''),
            raw: $message,
            attachments: $this->attachments($message),
            eventId: (string) ($message['id'] ?? ''),
            sentAt: isset($message['timestamp']) ? new DateTimeImmutable('@'.(int) $message['timestamp']) : null,
        );
    }

    /** @param  array<string, mixed>  $message */
    protected function action(ThreadId $threadId, Author $author, array $message, string $id, string $fallback): Action
    {
        [$actionId, $value] = array_pad(explode('|', $id, 2), 2, null);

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

    /**
     * @param  array<string, mixed>  $message
     * @return array<int, Attachment>
     */
    protected function attachments(array $message): array
    {
        foreach (['image', 'document', 'audio', 'video', 'sticker'] as $type) {
            $media = $message[$type] ?? null;

            if (! is_array($media) || ! isset($media['id'])) {
                continue;
            }

            return [Attachment::fromConnection(
                $this->connection(),
                (string) $media['id'],
                $media['filename'] ?? $type,
                $media['mime_type'] ?? null,
                type: match ($type) {
                    'image', 'sticker' => AttachmentType::Image,
                    'audio' => AttachmentType::Audio,
                    'video' => AttachmentType::Video,
                    default => AttachmentType::File,
                },
            )];
        }

        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $payload = $this->payload($content);

        if (($payload['type'] ?? null) !== 'text') {
            return $this->sendPayload($threadId, $payload);
        }

        $body = (string) ($payload['text']['body'] ?? '');
        $sent = null;

        do {
            $chunk = mb_substr($body, 0, 4096);
            $body = mb_substr($body, 4096);
            $payload['text']['body'] = $chunk;
            $sent = $this->sendPayload($threadId, $payload);
        } while ($body !== '');

        return $sent;
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        throw new RuntimeException('WhatsApp does not support editing messages.');
    }

    /** @param  iterable<int, string>  $deltas */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        $content = '';

        foreach ($deltas as $delta) {
            $content .= $delta;
        }

        return $content === ''
            ? new SentMessage($threadId, '')
            : $this->send($threadId, Markdown::make($content));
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
            'template' => array_filter([
                'name' => $name,
                'language' => ['code' => $language],
                'components' => $components === [] ? null : $components,
            ], fn (mixed $value): bool => $value !== null),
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

    /** @param  array<int, Attachment>  $attachments */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        if ($attachments === []) {
            return $this->send($threadId, $content);
        }

        $payload = $this->payload($content);
        $body = ($payload['type'] ?? null) === 'text' ? (string) ($payload['text']['body'] ?? '') : '';
        $captionIndex = null;

        if ($body !== '' && mb_strlen($body) <= 1024) {
            foreach ($attachments as $index => $attachment) {
                if ($this->supportsCaption($attachment)) {
                    $captionIndex = $index;

                    break;
                }
            }
        }

        $sent = null;

        if ($captionIndex === null && $body !== '' && ($payload['type'] ?? null) === 'text') {
            $sent = $this->send($threadId, $content);
        }

        foreach ($attachments as $index => $attachment) {
            $sent = $this->upload($threadId, $attachment, $index === $captionIndex ? $body : null);
        }

        if (($payload['type'] ?? null) !== 'text') {
            $sent = $this->sendPayload($threadId, $payload);
        }

        return $sent;
    }

    /** @return array{url: string, headers: array<string, string>} */
    public function attachment(string $reference): array
    {
        $media = (array) $this->http()->get($reference)->throw()->json();
        $url = (string) ($media['url'] ?? '');

        if ($url === '') {
            throw new RuntimeException('WhatsApp media response did not include a download URL.');
        }

        return ['url' => $url, 'headers' => ['Authorization' => 'Bearer '.$this->token('access_token')]];
    }

    protected function upload(ThreadId $threadId, Attachment $attachment, ?string $caption = null): SentMessage
    {
        $type = match (true) {
            $attachment->mimeType === 'image/webp' => 'sticker',
            $attachment->type === AttachmentType::Image && in_array($attachment->mimeType, ['image/jpeg', 'image/png'], true) => 'image',
            $attachment->type === AttachmentType::Image => 'document',
            $attachment->type === AttachmentType::Audio => 'audio',
            $attachment->type === AttachmentType::Video => 'video',
            $attachment->type === AttachmentType::File => 'document',
        };
        $name = $attachment->name ?? $type;
        $headers = $attachment->mimeType === null ? [] : ['Content-Type' => $attachment->mimeType];
        $result = (array) $this->http()
            ->attach('file', $attachment->contents(), $name, $headers)
            ->post($this->token('phone_number_id').'/media', ['messaging_product' => 'whatsapp'])
            ->throw()
            ->json();
        $mediaId = (string) ($result['id'] ?? '');

        if ($mediaId === '') {
            throw new RuntimeException('WhatsApp media upload did not return a media ID.');
        }

        return $this->sendPayload($threadId, [
            'type' => $type,
            $type => array_filter([
                'id' => $mediaId,
                'filename' => $type === 'document' ? $name : null,
                'caption' => $this->supportsCaption($attachment) ? $caption : null,
            ], fn (?string $value): bool => $value !== null),
        ]);
    }

    protected function supportsCaption(Attachment $attachment): bool
    {
        return $attachment->type !== AttachmentType::Audio && $attachment->mimeType !== 'image/webp';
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
            throw new RuntimeException('WhatsApp API did not return a message ID.');
        }

        return new SentMessage($threadId, $id, $result);
    }

    protected function http(): PendingRequest
    {
        $version = (string) ($this->config['api_version'] ?? 'v25.0');
        $baseUrl = rtrim((string) ($this->config['api_url'] ?? 'https://graph.facebook.com'), '/');

        return Http::baseUrl("{$baseUrl}/{$version}")
            ->withToken($this->token('access_token'))
            ->asJson();
    }

    protected function query(Request $request, string $key): string
    {
        return (string) ($request->query($key) ?? $request->query(str_replace('.', '_', $key)));
    }
}
