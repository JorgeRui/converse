<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Converse\Action;
use Laravel\Converse\Bot;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\MessageContext;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Thread;
use RuntimeException;

class AgentRunner
{
    public const string APPROVE_ACTION = 'converse-approve-tools';

    public const string REJECT_ACTION = 'converse-reject-tools';

    public function __construct(
        protected Container $container,
        protected ThreadStore $store,
        protected AgentContext $context,
    ) {}

    public function handle(Bot $bot, Message $message, Thread $thread, ?MessageContext $context = null): void
    {
        $user = $message->user();
        $agent = $this->resolve($bot, $message, $thread, $user);

        if ($user !== null && $agent instanceof RemembersConversations) {
            $conversationId = $this->store->agentConversation($bot->name, $message->threadId, $agent::class);

            $conversationId === null
                ? $agent->forUser($user)
                : $agent->continue($conversationId, as: $user);
        }

        $completed = null;
        $this->context->enter($thread);

        try {
            $skipped = $context instanceof MessageContext ? $context->skipped : [];
            $messages = collect([...$skipped, $message]);
            $prompt = $messages->pluck('text')->implode("\n\n");
            $attachments = $messages->flatMap(fn (Message $message): array => $message->attachments)->all();

            $response = $agent->stream($prompt, Files::from($attachments))
                ->then(function (StreamedAgentResponse $response) use (&$completed): void {
                    $completed = $response;
                });

            $thread->stream($response);
        } finally {
            $this->context->leave();
        }

        if ($user !== null && $completed?->conversationId !== null) {
            $this->store->putAgentConversation($bot->name, $message->threadId, $agent::class, $completed->conversationId);
        }

        if ($completed?->pendingApprovals->isNotEmpty()) {
            $this->requestApproval($bot, $message, $thread, $completed);
        }
    }

    public function handles(Action $action): bool
    {
        return in_array($action->actionId, [self::APPROVE_ACTION, self::REJECT_ACTION], true);
    }

    public function resolveApproval(Bot $bot, Action $action, Thread $thread): void
    {
        $continuation = $this->store->consumeApproval(
            (string) $action->value,
            $bot->name,
            $action->threadId,
            $action->author->id,
        );

        if ($continuation === null || ! $continuation['message'] instanceof Message) {
            $thread->sendEphemeral('This approval request is invalid or has expired.');

            return;
        }

        $user = $thread->user();

        if ($user === null) {
            $thread->sendEphemeral('Approval requires an identified application user.');

            return;
        }

        $message = $continuation['message'];
        $agent = $this->resolve($bot, $message, $thread, $user);

        if (! $agent instanceof RemembersConversations || ! is_string($continuation['conversation_id'])) {
            $thread->sendEphemeral('This agent cannot resume approval requests.');

            return;
        }

        $ids = collect((array) $continuation['approval_ids'])
            ->mapWithKeys(fn (string $id): array => [$id => $action->actionId === self::APPROVE_ACTION])
            ->all();

        $agent->continue($continuation['conversation_id'], as: $user);

        $completed = null;
        $this->context->enter($thread);

        try {
            $response = $agent->stream(Decisions::from($ids))
                ->then(function (StreamedAgentResponse $response) use (&$completed): void {
                    $completed = $response;
                });

            $thread->stream($response);
        } finally {
            $this->context->leave();
        }

        if ($completed?->conversationId !== null) {
            $this->store->putAgentConversation($bot->name, $action->threadId, $agent::class, $completed->conversationId);
        }

        if ($continuation['card'] instanceof SentMessage) {
            $decision = $action->actionId === self::APPROVE_ACTION ? 'Approved' : 'Rejected';

            $thread->edit($continuation['card'], Card::make("{$decision} tool request"));
        }

        if ($completed?->pendingApprovals->isNotEmpty()) {
            $this->requestApproval($bot, $message, $thread, $completed);
        }
    }

    protected function resolve(Bot $bot, Message $message, Thread $thread, ?Authenticatable $user): Agent
    {
        $resolver = $bot->agentResolver();

        $agent = $resolver instanceof Closure
            ? $this->container->call($resolver, compact('message', 'thread', 'user'))
            : $this->container->make($resolver ?? throw new RuntimeException("Bot [{$bot->name}] has no agent."));

        if (! $agent instanceof Agent) {
            throw new RuntimeException("Bot [{$bot->name}] did not resolve a Laravel AI agent.");
        }

        return $agent;
    }

    protected function requestApproval(Bot $bot, Message $message, Thread $thread, StreamedAgentResponse $response): void
    {
        $user = $message->user();

        if ($user === null || $response->conversationId === null) {
            $thread->send('Tool approval requires an identified application user and durable Laravel AI memory.');

            return;
        }

        $token = Str::random(40);
        $tools = $response->pendingApprovals->pluck('tool')->join(', ');

        $continuation = [
            'bot' => $bot->name,
            'threadId' => $message->threadId->encode(),
            'author' => $message->author->id,
            'message' => $message,
            'conversation_id' => $response->conversationId,
            'approval_ids' => $response->pendingApprovals->pluck('id')->all(),
            'card' => null,
        ];

        $this->store->putApproval($token, $continuation);

        $continuation['card'] = $thread->send(
            Card::make('Approval required')
                ->text("The agent wants to use: {$tools}")
                ->actions(
                    Button::make(self::APPROVE_ACTION)->label('Approve')->value($token)->primary(),
                    Button::make(self::REJECT_ACTION)->label('Reject')->value($token)->danger(),
                ),
        );

        $this->store->putApproval($token, $continuation);
    }
}
