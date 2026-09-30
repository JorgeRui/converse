<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Throwable;

class GithubDriver extends Driver implements SupportsAddReactions, SupportsDeleteMessages, SupportsEditMessages, SupportsFindChannels, SupportsFindUsers, SupportsGetChannels, SupportsGetUsers, SupportsListMessages, SupportsRemoveReactions
{
    protected const string BASE_URL = 'https://api.github.com';

    protected const string API_VERSION = '2022-11-28';

    protected const string REVIEW_THREAD = 'rc';

    protected const int PER_PAGE = 100;

    /** @var array<int, string> */
    protected const array REACTIONS = ['+1', '-1', 'laugh', 'confused', 'heart', 'hooray', 'rocket', 'eyes'];

    public function verify(Request $request): bool
    {
        $secret = $this->token('webhook_secret');

        return $secret !== '' && hash_equals(
            'sha256='.hash_hmac('sha256', $request->getContent(), $secret),
            (string) $request->header('X-Hub-Signature-256'),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Command>
     */
    public function events(array $payload): iterable
    {
        $repository = (string) data_get($payload, 'repository.full_name', '');
        $action = (string) ($payload['action'] ?? '');
        $comment = (array) ($payload['comment'] ?? []);

        if ($repository === '') {
            return;
        }

        yield from match (true) {
            $comment !== [] && isset($payload['issue']) => $this->commentEvents($comment, $this->thread($repository, (string) data_get($payload, 'issue.number', '')), 'comment:'.($comment['id'] ?? ''), $action, $payload),
            $comment !== [] && isset($payload['pull_request']) => $this->reviewCommentEvents($comment, $repository, $action, $payload),
            default => $this->bodyEvents($repository, $action, $payload),
        };
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Command>
     */
    protected function reviewCommentEvents(array $comment, string $repository, string $action, array $payload): iterable
    {
        $number = (string) data_get($payload, 'pull_request.number', '');
        $root = (string) ($comment['in_reply_to_id'] ?? $comment['id'] ?? '');

        return $this->commentEvents(
            $comment,
            $this->thread($repository, $number === '' ? '' : $number.':'.static::REVIEW_THREAD.':'.$root),
            'review_comment:'.($comment['id'] ?? ''),
            $action,
            $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Command>
     */
    protected function bodyEvents(string $repository, string $action, array $payload): iterable
    {
        $issue = (array) ($payload['issue'] ?? $payload['pull_request'] ?? []);
        $number = (string) ($issue['number'] ?? '');

        if (! in_array($action, ['opened', 'edited', 'deleted'], true)) {
            return [];
        }

        if ($action === 'edited' && (! isset($payload['changes']['body']) || isset($payload['review']))) {
            return [];
        }

        return $this->commentEvents(
            $issue,
            $this->thread($repository, $number),
            'issue:'.$number,
            $action === 'opened' ? 'created' : $action,
            $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $comment
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Command>
     */
    protected function commentEvents(array $comment, ?Thread $thread, string $messageId, string $action, array $payload): iterable
    {
        if (! $thread instanceof Thread) {
            return;
        }

        $eventId = $action.':'.$messageId.($action === 'edited' ? ':'.($comment['updated_at'] ?? '') : '');

        if ($action === 'deleted') {
            yield new MessageDeleted(
                thread: $thread,
                messageId: $messageId,
                user: $this->user((array) ($comment['user'] ?? [])),
                deletedAt: $this->timestamp(null),
                eventId: $eventId,
                raw: $payload,
            );

            return;
        }

        if ($action !== 'created' && $action !== 'edited') {
            return;
        }

        $message = $this->message($comment, $thread, $messageId, $eventId);

        if ($action === 'edited') {
            yield new MessageUpdated($message);

            return;
        }

        yield $this->commandEvent($message, $payload) ?? $message;
    }

    /**
     * @param  array<string, mixed>  $comment
     */
    protected function message(array $comment, Thread $thread, string $messageId, ?string $eventId): Message
    {
        $text = (string) ($comment['body'] ?? '');
        $createdAt = (string) ($comment['created_at'] ?? '');
        $updatedAt = (string) ($comment['updated_at'] ?? '');

        return new Message(
            thread: $thread,
            text: $text,
            user: $this->user((array) ($comment['user'] ?? [])),
            sentAt: $this->timestamp($createdAt),
            isMention: $this->isMention($text),
            id: $messageId,
            eventId: $eventId,
            editedAt: $updatedAt === '' || $updatedAt === $createdAt ? null : $this->timestamp($updatedAt),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function commandEvent(Message $message, array $payload): ?Command
    {
        $text = Str::trim($message->text());

        if (! Str::startsWith($text, '/')) {
            return null;
        }

        $length = strcspn($text, " \t\n\r\0\x0B");
        $command = Str::ltrim(substr($text, 0, $length), '/');

        if ($command === '') {
            return null;
        }

        return new Command(
            thread: $message->thread(),
            command: $command,
            user: $message->user(),
            text: Str::trim(substr($text, $length)),
            eventId: $message->eventId(),
            raw: $payload,
        );
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        [$number, $reply] = $this->target($thread);
        $body = ['body' => $this->body($content)];

        $result = $reply === null
            ? $this->api('POST', $this->path($thread, "issues/{$number}/comments"), $body)
            : $this->api('POST', $this->path($thread, "pulls/{$number}/comments/{$reply}/replies"), $body);

        return new SentMessage($thread, ($reply === null ? 'comment:' : 'review_comment:').($result['id'] ?? ''), $result);
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('PATCH', $this->comment($thread, $messageId), ['body' => $this->body($content)]);

        return new SentMessage($thread, $messageId, $result);
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        if (Str::startsWith($messageId, 'issue:')) {
            throw new DriverException('GitHub cannot delete the body of an issue or pull request.');
        }

        $this->api('DELETE', $this->comment($thread, $messageId));
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('POST', $this->comment($thread, $messageId).'/reactions', ['content' => $this->reaction($emoji)]);
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $path = $this->comment($thread, $messageId).'/reactions';
        $content = $this->reaction($emoji);
        $username = Str::lower($this->botUsername());

        $reaction = collect($this->api('GET', $path, ['content' => $content, 'per_page' => static::PER_PAGE]))
            ->first(fn (mixed $reaction): bool => is_array($reaction)
                && ($reaction['content'] ?? null) === $content
                && Str::lower((string) data_get($reaction, 'user.login', '')) === $username);

        if (is_array($reaction) && isset($reaction['id'])) {
            $this->api('DELETE', $path.'/'.$reaction['id']);
        }
    }

    /**
     * @return iterable<int, Message>
     */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? static::MAX_MESSAGES : max(1, min($limit, static::MAX_MESSAGES));

        return LazyCollection::make(fn (): Generator => $this->reversedTail($this->comments($thread, $cursor), $limit));
    }

    /**
     * @return Generator<int, Message>
     */
    protected function comments(Thread $thread, ?string $before): Generator
    {
        [$number, $reply] = $this->target($thread);

        if ($reply === null) {
            if ($before === 'issue:'.$number) {
                return;
            }

            yield $this->message($this->api('GET', $this->path($thread, "issues/{$number}")), $thread, 'issue:'.$number, null);
        }

        $path = $this->path($thread, $reply === null ? "issues/{$number}/comments" : "pulls/{$number}/comments");
        $prefix = $reply === null ? 'comment:' : 'review_comment:';
        $page = 1;

        do {
            $comments = $this->api('GET', $path, ['per_page' => static::PER_PAGE, 'page' => $page++]);

            foreach ($comments as $comment) {
                if (! is_array($comment) || ! $this->belongsToThread($comment, $reply)) {
                    continue;
                }

                $id = $prefix.($comment['id'] ?? '');

                if ($id === $before) {
                    return;
                }

                yield $this->message($comment, $thread, $id, null);
            }
        } while (count($comments) === static::PER_PAGE);
    }

    /**
     * @param  array<string, mixed>  $comment
     */
    protected function belongsToThread(array $comment, ?string $reply): bool
    {
        return $reply === null || (string) ($comment['in_reply_to_id'] ?? $comment['id'] ?? '') === $reply;
    }

    public function getChannel(string $id): Channel
    {
        $repository = $this->api('GET', 'repos/'.$id);

        return new Channel(
            id: (string) ($repository['full_name'] ?? $id),
            name: isset($repository['name']) ? (string) $repository['name'] : null,
            isDirectMessage: false,
            memberCount: null,
            resolver: null,
        );
    }

    public function findChannel(string $name): ?Channel
    {
        $repository = $this->find('repos/'.Str::ltrim($name, '#@/'));

        if (! isset($repository['full_name'])) {
            return null;
        }

        $id = (string) $repository['full_name'];

        return new Channel($id, isset($repository['name']) ? (string) $repository['name'] : null, false, null, fn (): Channel => $this->getChannel($id));
    }

    public function findUser(string $username): ?User
    {
        return $this->getUser($username);
    }

    public function getUser(string $id): ?User
    {
        $user = $this->find('users/'.rawurlencode(Str::ltrim($id, '@')));

        return isset($user['login']) ? $this->user($user) : null;
    }

    public function mention(User|string $user): Markdown
    {
        $login = $user instanceof User ? $user->username() ?? $user->id() : $user;

        return Markdown::make('@'.Str::ltrim($login, '@'));
    }

    protected function thread(string $repository, string $id): ?Thread
    {
        return $id === '' ? null : new Thread($this->connection(), $repository, $id);
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function target(Thread $thread): array
    {
        $segments = explode(':', (string) $thread->id());

        if ($segments[0] === '') {
            throw new DriverException('GitHub messages require an issue or pull request thread.');
        }

        return count($segments) === 3 && $segments[1] === static::REVIEW_THREAD
            ? [$segments[0], $segments[2]]
            : [$segments[0], null];
    }

    protected function comment(Thread $thread, string $messageId): string
    {
        [$type, $id] = array_pad(explode(':', $messageId, 2), 2, '');

        return $this->path($thread, match ($type) {
            'comment' => "issues/comments/{$id}",
            'review_comment' => "pulls/comments/{$id}",
            'issue' => "issues/{$id}",
            default => throw new DriverException("Unable to resolve the GitHub comment [{$messageId}]."),
        });
    }

    protected function path(Thread $thread, string $path): string
    {
        return 'repos/'.$thread->channel()->id().'/'.$path;
    }

    protected function body(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? CardRenderer::render($content) : (string) $content;
    }

    protected function reaction(Emoji|string $emoji): string
    {
        if (is_string($emoji) && in_array($emoji, static::REACTIONS, true)) {
            return $emoji;
        }

        return match (Emoji::parse($emoji)) {
            Emoji::ThumbsUp => '+1',
            Emoji::ThumbsDown => '-1',
            Emoji::Laugh => 'laugh',
            Emoji::Thinking => 'confused',
            Emoji::Heart => 'heart',
            Emoji::Party => 'hooray',
            Emoji::Rocket => 'rocket',
            Emoji::Eyes => 'eyes',
            default => throw new DriverException(sprintf('GitHub only supports the reactions [%s].', implode(', ', static::REACTIONS))),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function user(array $data): User
    {
        $login = (string) ($data['login'] ?? '');

        return new User(
            id: $login,
            name: isset($data['name']) ? (string) $data['name'] : null,
            username: $login === '' ? null : $login,
            isBot: ($data['type'] ?? null) === 'Bot',
            isSelf: $this->isSelf($login),
        );
    }

    protected function isSelf(string $login): bool
    {
        $username = Str::lower($this->botUsername());

        return $username !== '' && Str::lower($login) === $username;
    }

    protected function botUsername(): string
    {
        return Str::ltrim((string) ($this->config['bot_username'] ?? ''), '@');
    }

    protected function isMention(string $text): bool
    {
        $username = $this->botUsername();

        return $username !== '' && preg_match('/(?<![\\w.-])@'.preg_quote($username, '/').'(?![a-z0-9-])/i', $text) === 1;
    }

    protected function timestamp(mixed $timestamp): CarbonImmutable
    {
        return CarbonImmutable::parse(is_string($timestamp) && $timestamp !== '' ? $timestamp : 'now', 'UTC');
    }

    /**
     * @return array<string, mixed>
     */
    protected function find(string $path): array
    {
        try {
            return $this->api('GET', $path);
        } catch (DriverRequestException $driverRequestException) {
            if ($driverRequestException->response()->status() !== 404) {
                throw $driverRequestException;
            }

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function api(string $method, string $path, array $payload = []): array
    {
        return (array) $this->send($method, $path, $payload)->json();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function send(string $method, string $path, array $payload): Response
    {
        try {
            return Http::withToken($this->token('token'))
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => static::API_VERSION,
                ])
                ->timeout(30)
                ->setHandler($this->handler())
                ->send($method, $this->url($path), $method === 'GET' ? ['query' => $payload] : ['json' => $payload])
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($method, $path, $requestException);
        } catch (ConnectionException $exception) {
            throw $this->scrubbed($exception);
        }
    }

    protected function url(string $path): string
    {
        return Str::rtrim((string) ($this->config['base_url'] ?? static::BASE_URL), '/').'/'.$path;
    }

    protected function rejected(string $method, string $path, RequestException $requestException): DriverRequestException
    {
        return new DriverRequestException($this->scrub(sprintf(
            'GitHub API call [%s %s] failed with status [%d] and error [%s].',
            $method,
            $path,
            $requestException->response->status(),
            (string) $requestException->response->json('message', 'unknown error'),
        )), $requestException->response);
    }

    protected function scrubbed(Throwable $throwable): Throwable
    {
        $message = $this->scrub($throwable->getMessage());

        return match (true) {
            $message === $throwable->getMessage() => $throwable,
            $throwable instanceof ConnectionException => new ConnectionException($message),
            default => new DriverException($message),
        };
    }

    protected function scrub(string $message): string
    {
        $token = $this->token('token');

        return $token === '' ? $message : str_replace($token, '[redacted]', $message);
    }
}
