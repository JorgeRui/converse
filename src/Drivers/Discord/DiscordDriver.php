<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\SupportsAttachments;
use Laravel\Converse\Contracts\SupportsDirectMessages;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Contracts\SupportsModals;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\ModalResponse;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DiscordDriver extends Driver implements SupportsAttachments, SupportsDirectMessages, SupportsHistory, SupportsInlineResponses, SupportsModals, SupportsReactions, SupportsTyping
{
    protected const int PING = 1;

    protected const int APPLICATION_COMMAND = 2;

    protected const int MESSAGE_COMPONENT = 3;

    protected const int MODAL_SUBMIT = 5;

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
            self::MODAL_SUBMIT => response()->json(['type' => 5]),
            default => null,
        };
    }

    public function modalTrigger(Request $request): Action|Command|null
    {
        $payload = $request->all();
        $type = (int) ($payload['type'] ?? 0);
        $data = (array) ($payload['data'] ?? []);

        if ($type === self::APPLICATION_COMMAND) {
            return new Command(
                threadId: $this->threadId($payload),
                command: (string) ($data['name'] ?? ''),
                author: $this->author($payload),
                text: collect((array) ($data['options'] ?? []))
                    ->map(fn (array $option): string => (string) ($option['value'] ?? ''))
                    ->implode(' '),
                id: (string) ($payload['id'] ?? ''),
                raw: $payload,
            );
        }

        if ($type !== self::MESSAGE_COMPONENT) {
            return null;
        }

        [$actionId, $value] = array_pad(explode('|', (string) ($data['custom_id'] ?? ''), 2), 2, null);

        return new Action(
            threadId: $this->threadId($payload),
            actionId: (string) $actionId,
            author: $this->author($payload),
            value: $value,
            messageId: isset($payload['message']['id']) ? (string) $payload['message']['id'] : null,
            id: (string) ($payload['id'] ?? ''),
            raw: $payload,
        );
    }

    public function openModal(Action|Command $trigger, Modal $modal): Response
    {
        return response()->json([
            'type' => 9,
            'data' => ModalRenderer::render(
                $modal,
                $trigger->threadId,
                $trigger instanceof Command,
                $trigger instanceof Action ? $trigger->messageId : null,
            ),
        ]);
    }

    public function modalEvent(Request $request): ModalSubmission|ModalClosed|null
    {
        return $this->modalSubmission($request->all());
    }

    public function supportsModalValidation(): bool
    {
        return false;
    }

    public function respondToModal(ModalSubmission $submission, ?ModalResponse $response = null): Response
    {
        [, , , $deferResponse] = ModalRenderer::decodeRouting((string) ($submission->raw['data']['custom_id'] ?? ''));

        return response()->json(['type' => $deferResponse ? 5 : 6]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command|ModalSubmission>
     */
    public function events(array $payload): iterable
    {
        // Driver instances are cached; a token left by a handler that never replied would resolve the wrong interaction.
        $this->pendingInteractionToken = null;
        $this->pendingInteractionThreadId = null;

        $type = (int) ($payload['type'] ?? 0);
        $data = (array) ($payload['data'] ?? []);

        if ($type === self::APPLICATION_COMMAND) {
            // The deferred "thinking" response is resolved by the handler's first send().
            $this->pendingInteractionToken = (string) ($payload['token'] ?? '');
            $this->pendingInteractionThreadId = $this->threadId($payload);

            yield new Command(
                threadId: $this->pendingInteractionThreadId,
                command: (string) ($data['name'] ?? ''),
                author: $this->author($payload),
                text: collect((array) ($data['options'] ?? []))
                    ->map(fn (array $option): string => (string) ($option['value'] ?? ''))
                    ->implode(' '),
                id: (string) ($payload['id'] ?? ''),
                raw: $payload,
            );
        }

        if ($type === self::MESSAGE_COMPONENT) {
            [$actionId, $value] = array_pad(explode('|', (string) ($data['custom_id'] ?? ''), 2), 2, null);

            yield new Action(
                threadId: $this->threadId($payload),
                actionId: (string) $actionId,
                author: $this->author($payload),
                value: $value,
                messageId: isset($payload['message']['id']) ? (string) $payload['message']['id'] : null,
                id: (string) ($payload['id'] ?? ''),
                raw: $payload,
            );
        }

        if ($type === self::MODAL_SUBMIT && ($submission = $this->modalSubmission($payload, rememberResponse: true)) !== null) {
            yield $submission;
        }
    }

    /** @param array<string, mixed> $payload */
    protected function modalSubmission(array $payload, bool $rememberResponse = false): ?ModalSubmission
    {
        if ((int) ($payload['type'] ?? 0) !== self::MODAL_SUBMIT) {
            return null;
        }

        $data = (array) ($payload['data'] ?? []);
        [$modalId, $threadId, $metadata, $deferResponse, $messageId] = ModalRenderer::decodeRouting((string) ($data['custom_id'] ?? ''));
        $values = [];
        $this->collectModalValues((array) ($data['components'] ?? []), $values);

        if ($deferResponse && $rememberResponse) {
            $this->pendingInteractionToken = (string) ($payload['token'] ?? '');
            $this->pendingInteractionThreadId = $threadId;
        }

        return new ModalSubmission(
            threadId: $threadId,
            modalId: $modalId,
            author: $this->author($payload),
            values: $values,
            metadata: $metadata,
            messageId: $messageId,
            viewId: (string) ($payload['id'] ?? ''),
            id: (string) ($payload['id'] ?? ''),
            raw: $payload,
        );
    }

    /**
     * @param  array<int, mixed>  $components
     * @param  array<string, string>  $values
     */
    protected function collectModalValues(array $components, array &$values): void
    {
        foreach ($components as $item) {
            if (! is_array($item)) {
                continue;
            }

            $component = isset($item['component']) && is_array($item['component']) ? $item['component'] : $item;
            $customId = (string) ($component['custom_id'] ?? '');
            $value = $component['value'] ?? ($component['values'][0] ?? null);

            if ($customId !== '' && $value !== null) {
                $values[$customId] = (string) $value;
            }

            if (isset($component['components']) && is_array($component['components'])) {
                $this->collectModalValues($component['components'], $values);
            }
        }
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

        foreach ($attachments as $index => $attachment) {
            $request = $request->attach("files[{$index}]", $attachment->contents(), $attachment->name ?? "file{$index}");
        }

        $result = $request
            ->post("channels/{$threadId->channel}/messages", [
                'payload_json' => (string) json_encode($this->payload($content)),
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
        $result = $this->http()
            ->patch("channels/{$message->threadId->channel}/messages/{$message->id}", $payload)
            ->throw()
            ->json();

        return new SentMessage($message->threadId, $message->id, (array) $result);
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->http()
            ->put("channels/{$message->threadId->channel}/messages/{$message->id}/reactions/".rawurlencode(Emoji::unicode($emoji)).'/@me')
            ->throw();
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
        $result = (array) $this->http()
            ->get("channels/{$threadId->channel}/messages", ['limit' => 100])
            ->throw()
            ->json();

        foreach (array_reverse($result) as $message) {
            yield new Message(
                threadId: $threadId,
                text: $this->messageText($message),
                author: new Author(
                    id: (string) ($message['author']['id'] ?? ''),
                    username: $message['author']['username'] ?? null,
                    isBot: (bool) ($message['author']['bot'] ?? false),
                ),
                id: $message['id'] ?? null,
                raw: $message,
                attachments: $this->attachments($message),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Card|Markdown|string $content): array
    {
        return $content instanceof Card
            ? ComponentRenderer::render($content)
            : ['content' => (string) $content];
    }

    /** @param array<string, mixed> $message */
    protected function messageText(array $message): string
    {
        $content = (string) ($message['content'] ?? '');

        if ($content !== '') {
            return $content;
        }

        $embed = (array) ($message['embeds'][0] ?? []);
        $fields = collect((array) ($embed['fields'] ?? []))
            ->map(fn (array $field): string => (string) ($field['name'] ?? '').': '.(string) ($field['value'] ?? ''));

        return collect([$embed['title'] ?? null, $embed['description'] ?? null])
            ->merge($fields)
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->implode("\n\n");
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
        );
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl('https://discord.com/api/v10')
            ->withHeaders(['Authorization' => 'Bot '.$this->token('bot_token')])
            ->asJson();
    }
}
