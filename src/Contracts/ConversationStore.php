<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Support\LazyCollection;
use Laravel\Converse\Attachment;
use Laravel\Converse\Command;
use Laravel\Converse\Message;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface ConversationStore
{
    public function subscribe(ThreadId $threadId, ?string $bot = null): void;

    public function unsubscribe(ThreadId $threadId, ?string $bot = null): void;

    public function isSubscribed(ThreadId $threadId, ?string $bot = null): bool;

    /**
     * @return array<string, mixed>
     */
    public function state(ThreadId $threadId, ?string $bot = null): array;

    public function putState(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void;

    public function forgetState(ThreadId $threadId, string $name, ?string $bot = null): void;

    public function agentConversation(string $bot, ThreadId $threadId, string $agent): ?string;

    public function putAgentConversation(string $bot, ThreadId $threadId, string $agent, string $conversationId): void;

    public function appendUserMessage(string $bot, Message $message): bool;

    public function storeCommand(string $bot, Command $command): void;

    /**
     * @param  array<string, mixed>|null  $meta
     * @param  array<int, Attachment>  $attachments
     */
    public function storeAssistantMessage(?string $bot, SentMessage $sent, string $text, ?array $meta = null, array $attachments = []): void;

    public function updateAssistantMessage(?string $bot, SentMessage $sent, string $text): void;

    public function deleteAssistantMessage(?string $bot, SentMessage $sent): void;

    public function updateUserMessage(string $bot, MessageUpdated $event): void;

    public function deleteUserMessage(string $bot, MessageDeleted $event): void;

    /**
     * @return array<int, Message>
     */
    public function pendingMessages(string $bot, ThreadId $threadId): array;

    public function hasPendingMessages(string $bot, ThreadId $threadId): bool;

    /**
     * @param  array<int, Message>  $messages
     */
    public function completePendingMessages(string $bot, ThreadId $threadId, array $messages): void;

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(ThreadId $threadId, ?string $bot = null, bool $oldestFirst = false): LazyCollection;
}
