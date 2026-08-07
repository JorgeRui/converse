<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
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
use Laravel\Converse\Conversation;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ConversationStore;
use RuntimeException;

class AgentRunner
{
    public const string APPROVE_ACTION = 'converse-approve-tools';

    public const string REJECT_ACTION = 'converse-reject-tools';

    public function __construct(
        protected Container $container,
        protected ConversationStore $store,
        protected AgentContext $context,
    ) {}

    public function handle(Bot $bot, Message $message, Conversation $conversation): void
    {
        $agent = $this->resolve($bot, $message, $conversation);
        $user = $message->user();

        if ($user !== null && $agent instanceof RemembersConversations) {
            $conversationId = $this->store->agentConversation($bot->name, $message->key, $agent::class);

            $conversationId === null
                ? $agent->forUser($user)
                : $agent->continue($conversationId, as: $user);
        }

        $completed = null;
        $this->context->enter($conversation);

        try {
            $response = $agent->stream($message->text)
                ->then(function (StreamedAgentResponse $response) use (&$completed): void {
                    $completed = $response;
                });

            $conversation->stream($response);
        } finally {
            $this->context->leave();
        }

        if ($user !== null && $completed?->conversationId !== null) {
            $this->store->putAgentConversation($bot->name, $message->key, $agent::class, $completed->conversationId);
        }

        if ($completed?->pendingApprovals->isNotEmpty()) {
            $this->requestApproval($bot, $message, $conversation, $completed);
        }
    }

    public function handles(Action $action): bool
    {
        return in_array($action->actionId, [self::APPROVE_ACTION, self::REJECT_ACTION], true);
    }

    public function resolveApproval(Bot $bot, Action $action, Conversation $conversation): void
    {
        $continuation = $this->store->consumeApproval(
            (string) $action->value,
            $bot->name,
            $action->key,
            $action->author->id,
        );

        if ($continuation === null || ! $continuation['message'] instanceof Message) {
            $conversation->sendEphemeral('This approval request is invalid or has expired.');

            return;
        }

        $user = $conversation->user();

        if ($user === null) {
            $conversation->sendEphemeral('Approval requires an identified application user.');

            return;
        }

        $message = $continuation['message'];
        $agent = $this->resolve($bot, $message, $conversation);

        if (! $agent instanceof RemembersConversations || ! is_string($continuation['conversation_id'])) {
            $conversation->sendEphemeral('This agent cannot resume approval requests.');

            return;
        }

        $ids = collect((array) $continuation['approval_ids'])
            ->mapWithKeys(fn (string $id): array => [$id => $action->actionId === self::APPROVE_ACTION])
            ->all();

        $agent->continue($continuation['conversation_id'], as: $user);

        $completed = null;
        $this->context->enter($conversation);

        try {
            $response = $agent->stream(Decisions::from($ids))
                ->then(function (StreamedAgentResponse $response) use (&$completed): void {
                    $completed = $response;
                });

            $conversation->stream($response);
        } finally {
            $this->context->leave();
        }

        if ($completed?->conversationId !== null) {
            $this->store->putAgentConversation($bot->name, $action->key, $agent::class, $completed->conversationId);
        }

        if ($continuation['card'] instanceof SentMessage) {
            $decision = $action->actionId === self::APPROVE_ACTION ? 'Approved' : 'Rejected';

            $conversation->edit($continuation['card'], Card::make("{$decision} tool request"));
        }

        if ($completed?->pendingApprovals->isNotEmpty()) {
            $this->requestApproval($bot, $message, $conversation, $completed);
        }
    }

    protected function resolve(Bot $bot, Message $message, Conversation $conversation): Agent
    {
        $resolver = $bot->agentResolver();

        $agent = $resolver instanceof Closure
            ? $this->container->call($resolver, compact('message', 'conversation'))
            : $this->container->make($resolver ?? throw new RuntimeException("Bot [{$bot->name}] has no agent."));

        if (! $agent instanceof Agent) {
            throw new RuntimeException("Bot [{$bot->name}] did not resolve a Laravel AI agent.");
        }

        return $agent;
    }

    protected function requestApproval(Bot $bot, Message $message, Conversation $conversation, StreamedAgentResponse $response): void
    {
        $user = $message->user();

        if ($user === null || $response->conversationId === null) {
            $conversation->send('Tool approval requires an identified application user and durable Laravel AI memory.');

            return;
        }

        $token = Str::random(40);
        $tools = $response->pendingApprovals->pluck('tool')->join(', ');

        $continuation = [
            'bot' => $bot->name,
            'key' => $message->key->encode(),
            'author' => $message->author->id,
            'message' => $message,
            'conversation_id' => $response->conversationId,
            'approval_ids' => $response->pendingApprovals->pluck('id')->all(),
            'card' => null,
        ];

        $this->store->putApproval($token, $continuation);

        $continuation['card'] = $conversation->send(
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
