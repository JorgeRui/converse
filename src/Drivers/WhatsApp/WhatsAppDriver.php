<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsCreateTemplateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppDriver extends Driver implements SupportsCreateAttachments, SupportsCreateDirectMessages, SupportsCreateInlineResponses, SupportsCreateReactions, SupportsCreateReadReceipts, SupportsCreateTemplateMessages, SupportsDeleteReactions, SupportsGetAttachments, SupportsUpdateStatuses
{
    /** @var array<string, AttachmentType> */
    protected const array MEDIA = [
        'image' => AttachmentType::Image,
        'sticker' => AttachmentType::Image,
        'document' => AttachmentType::Document,
        'audio' => AttachmentType::Audio,
        'video' => AttachmentType::Video,
    ];

    /** @var array<int, string> */
    protected const array MEDIA_HOSTS = ['graph.facebook.com', 'lookaside.fbsbx.com', '*.fbcdn.net', '*.whatsapp.net'];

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
            ? response($this->query($request, 'hub.challenge'), headers: ['Content-Type' => 'text/plain; charset=UTF-8'])
            : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        $values = collect((array) data_get($payload, 'entry.*.changes.*', []))
            ->where('field', 'messages')
            ->pluck('value')
            ->filter(fn (mixed $value): bool => (string) data_get($value, 'metadata.phone_number_id') === $this->token('phone_number_id'));

        foreach ($values as $value) {
            foreach ((array) data_get($value, 'messages', []) as $message) {
                if (! is_array($message)) {
                    continue;
                }

                yield from $this->messageEvents($message, (array) collect((array) data_get($value, 'contacts', []))
                    ->firstWhere('wa_id', $message['from'] ?? null));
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

        $user = new User($from, name: $contact['profile']['name'] ?? $from);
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
                $user,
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
                yield $this->action($threadId, $user, $message, $replyId, (string) ($reply['title'] ?? ''));
            }

            return;
        }

        if ($type === 'button' && is_array($message['button'] ?? null)) {
            $payload = (string) ($message['button']['payload'] ?? '');

            if ($payload !== '') {
                yield $this->action($threadId, $user, $message, $payload, (string) ($message['button']['text'] ?? ''));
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
            $user,
            sentAt: CarbonImmutable::createFromTimestamp((int) $message['timestamp'], 'UTC'),
            isDirectMessage: true,
            id: $id,
            meta: ['raw' => $message],
            eventId: $id,
            attachments: $this->attachments($message),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<int, Attachment>
     */
    protected function attachments(array $message): array
    {
        $type = (string) ($message['type'] ?? '');
        $media = is_array($message[$type] ?? null) ? $message[$type] : [];

        if (! array_key_exists($type, self::MEDIA) || ($media['id'] ?? '') === '') {
            return [];
        }

        return [new Attachment(
            type: self::MEDIA[$type],
            mimeType: isset($media['mime_type']) ? Str::before((string) $media['mime_type'], ';') : Attachment::DEFAULT_MIME_TYPE,
            name: $media['filename'] ?? null,
            size: isset($media['file_size']) ? (int) $media['file_size'] : null,
            id: (string) $media['id'],
        )];
    }

    public function download(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $id = (string) $attachment->id;

        if (preg_match('/^[A-Za-z0-9_-]{1,256}$/', $id) !== 1) {
            throw new AttachmentException('Refusing to resolve a WhatsApp attachment with a malformed media ID.');
        }

        $media = (array) $this->http()->timeout(max(1, $timeout))->get($id)->throw()->json();
        $url = (string) ($media['url'] ?? '');

        if (! $this->trusted($url, self::MEDIA_HOSTS)) {
            throw new AttachmentException('Refusing to download a WhatsApp attachment from an untrusted host.');
        }

        return $this->fetch($url, ['Authorization' => 'Bearer '.$this->token('access_token')], $maxBytes, $timeout);
    }

    public function sendAttachment(ThreadId $threadId, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $type = $attachment->type->value;

        $media = $this->isRemote($attachment)
            ? ['link' => (string) $attachment->url]
            : ['id' => $this->uploadMedia($attachment)];

        return $this->sendPayload($threadId, ['type' => $type, $type => [...$media, ...Arr::whereNotNull([
            'caption' => $caption === null || $type === 'audio' ? null : $this->caption($caption),
            'filename' => $type === 'document' ? $attachment->label() : null,
        ])]]);
    }

    protected function isRemote(Attachment $attachment): bool
    {
        return $attachment->contents === null
            && ! $attachment->isStored()
            && Str::startsWith((string) $attachment->url, 'https://');
    }

    protected function caption(Card|Markdown|string $caption): string
    {
        return $caption instanceof Card ? $caption->fallbackText() : (string) $caption;
    }

    protected function uploadMedia(Attachment $attachment): string
    {
        $result = (array) $this->http()
            ->attach('file', $attachment->contents(), $attachment->label(), ['Content-Type' => $attachment->mimeType])
            ->post($this->token('phone_number_id').'/media', [
                'messaging_product' => 'whatsapp',
                'type' => $attachment->mimeType,
            ])
            ->throw()
            ->json();

        return (string) ($result['id'] ?? throw new DriverException('Unable to resolve an uploaded WhatsApp media ID.'));
    }

    /** @param  array<string, mixed>  $message */
    protected function action(ThreadId $threadId, User $user, array $message, string $id, string $fallback): Action
    {
        $segments = explode('|', $id, 2);

        return new Action(
            $threadId,
            $segments[0],
            $user,
            value: $segments[1] ?? $fallback,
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
            'image' => (string) ($message['image']['caption'] ?? ''),
            'document' => (string) ($message['document']['caption'] ?? ''),
            'audio' => '',
            'video' => (string) ($message['video']['caption'] ?? ''),
            'sticker' => '',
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
        $payload = $this->payload($content, $threadId);

        if (($payload['type'] ?? null) !== 'text') {
            return $this->sendPayload($threadId, $payload);
        }

        foreach (mb_str_split((string) ($payload['text']['body'] ?? ''), 4096) ?: [''] as $chunk) {
            $payload['text']['body'] = $chunk;
            $sent = $this->sendPayload($threadId, $payload);
        }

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
        $this->messages([
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ]);
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        if ($messageId === null || $messageId === '') {
            return;
        }

        $this->messages([
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ]);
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
    protected function payload(Card|Markdown|string $content, ThreadId $threadId): array
    {
        return $content instanceof Card
            ? $this->forThread($threadId, fn (): array => CardRenderer::render($content))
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
        $result = (array) $this->messages([
            ...$payload,
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $threadId->channel,
        ])->json();
        $id = (string) ($result['messages'][0]['id'] ?? '');

        if ($id === '' && ($payload['type'] ?? null) !== 'reaction') {
            throw new DriverException('Unable to resolve a WhatsApp message ID.');
        }

        return new SentMessage($threadId, $id, $result);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function messages(array $payload): ClientResponse
    {
        return $this->http()->post($this->token('phone_number_id').'/messages', $payload)->throw();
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
