<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\SupportsAttachments;
use Laravel\Converse\Contracts\SupportsDirectMessages;
use Laravel\Converse\Contracts\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\SupportsExternalOptions;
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
use Laravel\Converse\Modals\OptionGroup;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\OptionsLoad;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SlackDriver extends Driver implements SupportsAttachments, SupportsDirectMessages, SupportsEphemeralMessages, SupportsExternalOptions, SupportsHistory, SupportsInlineResponses, SupportsModals, SupportsReactions, SupportsTyping
{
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

        if (in_array($this->requestPayload($request)['type'] ?? null, ['view_submission', 'view_closed'], true)) {
            return response('');
        }

        return null;
    }

    public function modalTrigger(Request $request): Action|Command|null
    {
        $payload = $this->requestPayload($request);

        if (isset($payload['command'])) {
            return $this->commandEvent($payload);
        }

        if (($payload['type'] ?? null) !== 'block_actions') {
            return null;
        }

        foreach ($this->actionEvents($payload) as $action) {
            return $action;
        }

        return null;
    }

    public function openModal(Action|Command $trigger, Modal $modal): Response
    {
        $this->api('views.open', [
            'trigger_id' => (string) ($trigger->raw['trigger_id'] ?? ''),
            'view' => ModalRenderer::render($modal, $trigger->threadId, $trigger instanceof Action ? $trigger->messageId : null),
        ]);

        return response('');
    }

    public function modalEvent(Request $request): ModalSubmission|ModalClosed|null
    {
        return $this->modalEventFromPayload($this->requestPayload($request));
    }

    public function supportsModalValidation(): bool
    {
        return true;
    }

    public function respondToModal(ModalSubmission $submission, ?ModalResponse $response = null): Response
    {
        if ($response === null || $response->action === 'close') {
            return response('');
        }

        $payload = ['response_action' => $response->action];

        if ($response->action === 'errors') {
            $payload['errors'] = $response->errors;
        }

        if (in_array($response->action, ['update', 'push'], true) && $response->modal !== null) {
            $payload['view'] = ModalRenderer::render($response->modal, $submission->threadId, $submission->messageId);
        }

        return response()->json($payload);
    }

    public function optionsLoad(Request $request): ?OptionsLoad
    {
        $payload = $this->requestPayload($request);

        if (($payload['type'] ?? null) !== 'block_suggestion') {
            return null;
        }

        $view = $payload['view'] ?? null;

        if (! is_array($view) || ! isset($view['private_metadata'], $view['callback_id'])) {
            return null;
        }

        try {
            [$threadId, $metadata] = $this->modalRouting($view);
        } catch (InvalidArgumentException) {
            return null;
        }

        return new OptionsLoad(
            threadId: $threadId,
            inputId: (string) ($payload['action_id'] ?? ''),
            query: (string) ($payload['value'] ?? ''),
            author: $this->interactivityAuthor($payload),
            modalId: (string) $view['callback_id'],
            metadata: $metadata,
            viewId: isset($view['id']) ? (string) $view['id'] : null,
            blockId: isset($payload['block_id']) ? (string) $payload['block_id'] : null,
            raw: $payload,
        );
    }

    /** @param array<int, SelectOption|OptionGroup> $options */
    public function respondToOptions(array $options): Response
    {
        if ($options !== [] && $options[0] instanceof OptionGroup) {
            return response()->json(['option_groups' => array_map($this->renderOptionGroup(...), $options)]);
        }

        return response()->json(['options' => array_map($this->renderOption(...), $options)]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command|ModalSubmission|ModalClosed>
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

        if (($event = $this->modalEventFromPayload($payload)) !== null) {
            yield $event;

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
            'reaction_removed' => [$this->reactionEvent($event, added: false)],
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

        yield $this->messageEvent(
            $event,
            isMention: $botUserId !== '' && Str::contains((string) ($event['text'] ?? ''), "<@{$botUserId}>"),
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function messageEvent(array $event, bool $isMention): Message
    {
        $channel = (string) ($event['channel'] ?? '');
        $ts = (string) ($event['ts'] ?? '');

        return new Message(
            threadId: new ThreadId($this->connection(), $channel, $event['thread_ts'] ?? ($ts !== '' ? $ts : null)),
            text: (string) ($event['text'] ?? ''),
            author: new Author(id: (string) ($event['user'] ?? ''), isBot: isset($event['bot_id'])),
            isMention: $isMention,
            isDirectMessage: ($event['channel_type'] ?? null) === 'im',
            id: "{$channel}:{$ts}",
            raw: $event,
            attachments: $this->attachments($event),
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

        return new Reaction(
            threadId: new ThreadId($this->connection(), (string) ($item['channel'] ?? '')),
            emoji: (string) ($event['reaction'] ?? ''),
            author: new Author(id: (string) ($event['user'] ?? '')),
            messageId: $item['ts'] ?? null,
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
        $channel = (string) ($payload['channel']['id'] ?? '');
        $message = (array) ($payload['message'] ?? []);
        $author = $this->interactivityAuthor($payload);

        foreach ($payload['actions'] ?? [] as $action) {
            yield new Action(
                threadId: new ThreadId($this->connection(), $channel, $message['thread_ts'] ?? $message['ts'] ?? null),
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
            threadId: new ThreadId($this->connection(), (string) ($payload['channel_id'] ?? '')),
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

    /** @param array<string, mixed> $payload */
    protected function modalEventFromPayload(array $payload): ModalSubmission|ModalClosed|null
    {
        if (! in_array($payload['type'] ?? null, ['view_submission', 'view_closed'], true)) {
            return null;
        }

        $view = (array) ($payload['view'] ?? []);
        [$threadId, $metadata, $messageId] = $this->modalRouting($view);
        $attributes = [
            'threadId' => $threadId,
            'modalId' => (string) ($view['callback_id'] ?? ''),
            'author' => $this->interactivityAuthor($payload),
            'metadata' => $metadata,
            'messageId' => $messageId,
            'viewId' => isset($view['id']) ? (string) $view['id'] : null,
            'id' => 'modal:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'raw' => $payload,
        ];

        return $payload['type'] === 'view_submission'
            ? new ModalSubmission(...(['values' => $this->modalValues($view)] + $attributes))
            : new ModalClosed(...(['cleared' => (bool) ($payload['is_cleared'] ?? false)] + $attributes));
    }

    /**
     * @param  array<string, mixed>  $view
     * @return array{ThreadId, string|null, string|null}
     */
    protected function modalRouting(array $view): array
    {
        $routing = json_decode((string) ($view['private_metadata'] ?? ''), true);
        $routing = is_array($routing) ? $routing : [];

        return [
            ThreadId::decode((string) ($routing['thread_id'] ?? '')),
            isset($routing['metadata']) ? (string) $routing['metadata'] : null,
            isset($routing['message_id']) ? (string) $routing['message_id'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $view
     * @return array<string, string>
     */
    protected function modalValues(array $view): array
    {
        $values = [];

        foreach ((array) ($view['state']['values'] ?? []) as $blockId => $actions) {
            foreach ((array) $actions as $actionId => $state) {
                $state = (array) $state;
                $value = $state['value']
                    ?? $state['selected_date']
                    ?? $state['selected_option']['value']
                    ?? $state['selected_user']
                    ?? $state['selected_channel']
                    ?? $state['selected_conversation']
                    ?? null;

                if ($value !== null) {
                    $values[(string) ($actionId ?: $blockId)] = (string) $value;
                }
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    protected function renderOption(SelectOption|OptionGroup $option): array
    {
        if (! $option instanceof SelectOption) {
            throw new RuntimeException('Slack option responses cannot mix options and option groups.');
        }

        $payload = [
            'text' => ['type' => 'plain_text', 'text' => $option->label],
            'value' => $option->value,
        ];

        if ($option->description !== null) {
            $payload['description'] = ['type' => 'plain_text', 'text' => $option->description];
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    protected function renderOptionGroup(SelectOption|OptionGroup $group): array
    {
        if (! $group instanceof OptionGroup) {
            throw new RuntimeException('Slack option responses cannot mix options and option groups.');
        }

        return [
            'label' => ['type' => 'plain_text', 'text' => $group->label],
            'options' => array_map($this->renderOption(...), $group->options),
        ];
    }

    /** @return array<string, mixed> */
    protected function requestPayload(Request $request): array
    {
        $payload = $request->input('payload');

        if (is_string($payload)) {
            $decoded = json_decode($payload, true);

            return is_array($decoded) ? $decoded : [];
        }

        return $request->all();
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.postMessage', array_replace($this->payload($threadId->channel, $content), array_filter([
            'thread_ts' => $threadId->thread,
        ], fn (mixed $value): bool => $value !== null)));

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

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, ?Author $to = null): SentMessage
    {
        if ($to === null) {
            return $this->send($threadId, $content);
        }

        $result = $this->api('chat.postEphemeral', array_replace($this->payload($threadId->channel, $content), array_filter([
            'thread_ts' => $threadId->thread,
            'user' => $to->id,
        ], fn (mixed $value): bool => $value !== null)));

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

        $result = $this->api('files.completeUploadExternal', array_filter([
            'files' => json_encode($files),
            'channel_id' => $threadId->channel,
            'thread_ts' => $threadId->thread,
            'initial_comment' => $content instanceof Card ? null : ((string) $content ?: null),
        ]), asForm: true);

        return $content instanceof Card
            ? $this->send($threadId, $content)
            : new SentMessage($threadId, (string) ($result['files'][0]['id'] ?? ''), $result);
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

    public function typing(ThreadId $threadId): void
    {
        if ($threadId->thread === null) {
            return;
        }

        $this->api('assistant.threads.setStatus', [
            'channel_id' => $threadId->channel,
            'thread_ts' => $threadId->thread,
            'status' => 'is thinking...',
        ]);
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        try {
            $stream = $this->api('chat.startStream', array_filter([
                'channel' => $threadId->channel,
                'thread_ts' => $threadId->thread,
            ]));
        } catch (Throwable) {
            return parent::stream($threadId, $deltas);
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

            $this->api('chat.appendStream', ['channel' => $threadId->channel, 'ts' => $ts, 'markdown_text' => $buffer]);

            $buffer = '';
            $lastAppend = microtime(true);
        }

        $result = $this->api('chat.stopStream', array_filter([
            'channel' => $threadId->channel,
            'ts' => $ts,
            'markdown_text' => $buffer,
        ]));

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

    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable
    {
        $result = $threadId->thread !== null
            ? $this->api('conversations.replies', ['channel' => $threadId->channel, 'ts' => $threadId->thread])
            : $this->api('conversations.history', ['channel' => $threadId->channel]);

        foreach ($result['messages'] ?? [] as $message) {
            yield new Message(
                threadId: $threadId,
                text: (string) ($message['text'] ?? ''),
                author: new Author(id: (string) ($message['user'] ?? $message['bot_id'] ?? ''), isBot: isset($message['bot_id'])),
                id: $message['ts'] ?? null,
                raw: $message,
                attachments: $this->attachments($message),
            );
        }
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
