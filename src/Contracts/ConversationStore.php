<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Support\LazyCollection;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

interface ConversationStore
{
    public function subscribe(ThreadId $threadId, ?string $bot = null): void;

    public function unsubscribe(ThreadId $threadId, ?string $bot = null): void;

    public function isSubscribed(ThreadId $threadId, ?string $bot = null): bool;

    public function startedThread(string $bot, ThreadId $threadId): bool;

    /**
     * @return array<string, mixed>
     */
    public function meta(ThreadId $threadId, ?string $bot = null): array;

    public function putMeta(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void;

    public function forgetMeta(ThreadId $threadId, string $name, ?string $bot = null): void;

    public function agentConversation(string $bot, ThreadId $threadId): ?string;

    public function putAgentConversation(string $bot, ThreadId $threadId, string $conversationId): void;

    public function appendUserMessage(string $bot, Message $message): bool;

    public function storeCommand(string $bot, Command $command): void;

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<int, Attachment>  $attachments
     */
    public function storeBotMessage(?string $bot, SentMessage $sent, string $text, array $meta = [], array $attachments = []): void;

    public function updateBotMessage(?string $bot, SentMessage $sent, string $text): void;

    public function deleteBotMessage(?string $bot, SentMessage $sent): void;

    public function isBotMessage(ThreadId $threadId, string $messageId, ?string $bot = null): bool;

    public function updateUserMessage(string $bot, MessageUpdated $event): void;

    public function deleteUserMessage(string $bot, MessageDeleted $event): void;

    /**
     * @return array<int, Message>
     */
    public function pendingMessages(string $bot, ThreadId $threadId): array;

    public function hasPendingMessages(string $bot, ThreadId $threadId): bool;

    public function completeUserMessage(string $bot, Message $message): void;

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(ThreadId $threadId, ?string $bot = null, ?int $limit = null, ?string $cursor = null): LazyCollection;
}
