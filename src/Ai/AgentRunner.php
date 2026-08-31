<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Exceptions\SteeredException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;
use Throwable;

class AgentRunner
{
    public const string APPROVE_ACTION = 'converse-approve-tools';

    public const string REJECT_ACTION = 'converse-reject-tools';

    protected const float TYPING_INTERVAL = 4.0;

    protected const float STEER_INTERVAL = 1.0;

    public function __construct(
        protected Container $container,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Bot $bot, Message $message, Thread $thread): void
    {
        $messages = collect([...$message->skipped, $message]);

        if (($delivery = $this->delivery($bot->name, $message->threadId, $messages)) !== null) {
            $thread->send($delivery);
            $this->conversations->forgetMeta($message->threadId, 'agent_delivery', $bot->name);

            return;
        }

        $thread->typing();

        $agent = $this->agentFor($bot, $message, $thread);
        $prompt = $messages->implode(fn (Message $turn): string => $turn->toContext(), "\n\n");

        if ($agent instanceof RemembersConversations) {
            $conversationId = $this->conversations->agentConversation($bot->name, $message->threadId);

            if ($conversationId === null) {
                $agent->forParticipant(new AgentParticipant(random_int(1, PHP_INT_MAX)));
            } else {
                $agent->continue($conversationId);
            }
        }

        $completed = $this->run(
            $agent,
            $prompt,
            AgentAttachments::for($messages),
            $thread,
            interrupted: fn (): bool => $this->coordinator->steered($bot->name, $message->threadId),
            onCompleted: $this->rememberDelivery($bot->name, $message->threadId, $messages),
        );

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    public function handlesApproval(Action $action): bool
    {
        return in_array($action->actionId, [self::APPROVE_ACTION, self::REJECT_ACTION], true);
    }

    public function handleApproval(Bot $bot, Action $action, Thread $thread): void
    {
        $continuation = $this->coordinator->consumeApproval(
            (string) $action->value,
            $bot->name,
            $action->threadId,
            $action->user->id,
        );

        if (! $continuation instanceof ApprovalContinuation) {
            $thread->sendEphemeral('This approval request is invalid or has expired.');

            return;
        }

        $message = $continuation->message;
        $agent = $this->agentFor($bot, $message, $thread);

        if (! $agent instanceof RemembersConversations) {
            $thread->sendEphemeral('This agent cannot resume approval requests.');

            return;
        }

        $ids = collect($continuation->approvalIds)
            ->mapWithKeys(fn (string $id): array => [$id => $action->actionId === self::APPROVE_ACTION])
            ->all();

        $thread->typing();

        $agent->continue($continuation->conversationId, as: $continuation->participant);

        try {
            $completed = $this->run(
                $agent,
                Decisions::from($ids),
                [],
                $thread,
                interrupted: fn (): bool => false,
                onCompleted: $this->rememberConversation($bot->name, $action->threadId),
            );
        } catch (Throwable $throwable) {
            $this->coordinator->putApproval((string) $action->value, $continuation);

            throw $throwable;
        }

        $decision = $action->actionId === self::APPROVE_ACTION ? 'Approved' : 'Rejected';
        $card = Card::make("{$decision} tool request");

        $thread->supports(Capability::UpdateMessage)
            ? $thread->edit($continuation->card, $card)
            : $thread->send($card);

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    /**
     * @param  array<int, File>  $attachments
     * @param  Closure(): bool  $interrupted
     * @param  Closure(StreamedAgentResponse, string): void  $onCompleted
     */
    protected function run(Agent $agent, mixed $prompt, array $attachments, Thread $thread, Closure $interrupted, Closure $onCompleted): ?StreamedAgentResponse
    {
        return $this->context->for($thread, function () use ($agent, $prompt, $attachments, $thread, $interrupted, $onCompleted): ?StreamedAgentResponse {
            $completed = null;

            $text = $this->consume(
                $agent->stream($prompt, $attachments)->then(
                    function (StreamedAgentResponse $response) use (&$completed): void {
                        $completed = $response;
                    },
                ),
                $thread,
                $interrupted,
            );

            if ($interrupted()) {
                if ($completed instanceof StreamedAgentResponse) {
                    $onCompleted($completed, '');
                }

                throw new SteeredException;
            }

            if ($completed instanceof StreamedAgentResponse) {
                $onCompleted($completed, $text);
            }

            if (trim($text) !== '') {
                $thread->send($text);
            }

            return $completed;
        });
    }

    /**
     * @param  iterable<int, mixed>  $stream
     * @param  Closure(): bool  $interrupted
     */
    protected function consume(iterable $stream, Thread $thread, Closure $interrupted): string
    {
        $adapter = new StreamAdapter;
        $text = '';
        $checkedAt = microtime(true);
        $typedAt = null;

        foreach ($stream as $event) {
            if ($event instanceof ToolCall && ($typedAt === null || microtime(true) - $typedAt >= self::TYPING_INTERVAL)) {
                $typedAt = microtime(true);

                $thread->typing("Running {$event->toolCall->name}...");
            }

            $text .= $adapter->text($event);

            if (microtime(true) - $checkedAt >= self::STEER_INTERVAL) {
                $checkedAt = microtime(true);

                if ($interrupted()) {
                    throw new SteeredException;
                }
            }
        }

        return $text;
    }

    protected function agentFor(Bot $bot, Message $message, Thread $thread): Agent
    {
        $resolver = $bot->agentResolver();

        $agent = $this->context->for($thread, fn (): mixed => $resolver instanceof Closure
            ? $this->container->call($resolver, ['message' => $message, 'thread' => $thread])
            : $this->container->make($resolver ?? throw new ShouldNotHappenException("Bot [{$bot->name}] has no agent.")));

        if (! $agent instanceof Agent) {
            throw new AgentException("Bot [{$bot->name}] did not resolve a Laravel AI agent.");
        }

        return $this->withConverseTools($agent, $bot->excludedTools);
    }

    /**
     * @param  array<int, class-string<Tool>>  $excluded
     */
    protected function withConverseTools(Agent $agent, array $excluded): Agent
    {
        if (! method_exists($agent, 'withTools')) {
            return $agent;
        }

        $agent->withTools(static function (array $declared) use ($excluded): array {
            $names = array_map(
                ToolNameResolver::resolve(...),
                array_filter($declared, static fn (object $tool): bool => $tool instanceof Tool),
            );

            return [
                ...$declared,
                ...Toolset::default()->reject(static fn (Tool $tool): bool => in_array($tool::class, $excluded, true)
                    || in_array(ToolNameResolver::resolve($tool), $names, true)),
            ];
        });

        return $agent;
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberDelivery(string $bot, ThreadId $threadId, Collection $messages): Closure
    {
        $remember = $this->rememberConversation($bot, $threadId);

        return function (StreamedAgentResponse $response, string $text) use ($remember, $bot, $threadId, $messages): void {
            $remember($response, $text);

            if (trim($text) !== '') {
                $this->conversations->putMeta($threadId, 'agent_delivery', [
                    'messages' => $this->messageKeys($messages),
                    'text' => $text,
                ], $bot);
            }
        };
    }

    /**
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberConversation(string $bot, ThreadId $threadId): Closure
    {
        return function (StreamedAgentResponse $response, string $text) use ($bot, $threadId): void {
            if ($response->conversationId !== null) {
                $this->conversations->putAgentConversation($bot, $threadId, $response->conversationId);
            }
        };
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    protected function delivery(string $bot, ThreadId $threadId, Collection $messages): ?string
    {
        $delivery = data_get($this->conversations->meta($threadId, $bot), 'agent_delivery');

        if (! is_array($delivery)
            || ! is_array($delivery['messages'] ?? null)
            || ! is_string($delivery['text'] ?? null)
            || $delivery['messages'] !== $this->messageKeys($messages)) {
            return null;
        }

        return $delivery['text'];
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<int, string>
     */
    protected function messageKeys(Collection $messages): array
    {
        return $messages
            ->map(fn (Message $message): string => $message->id ?? "storage:{$message->storageId}")
            ->sort()
            ->values()
            ->all();
    }

    protected function requestApproval(Bot $bot, Message $message, Thread $thread, ?StreamedAgentResponse $response): void
    {
        if (! $response instanceof StreamedAgentResponse || $response->pendingApprovals->isEmpty()) {
            return;
        }

        if ($response->conversationId === null) {
            $thread->send('Tool approval requires durable Laravel AI memory.');

            return;
        }

        $token = Str::random(40);
        $tools = $response->pendingApprovals->pluck('tool')->join(', ');

        $card = $thread->send(
            Card::make('Approval required')
                ->children(
                    Text::make("The agent wants to use: {$tools}"),
                    Actions::make(
                        Button::make(self::APPROVE_ACTION)->label('Approve')->value($token)->primary(),
                        Button::make(self::REJECT_ACTION)->label('Reject')->value($token)->danger(),
                    ),
                ),
        );

        $this->coordinator->putApproval($token, new ApprovalContinuation(
            $bot->name,
            $message->threadId->encode(),
            $message->user->id,
            $message,
            $response->conversationId,
            $response->pendingApprovals->pluck('id')->all(),
            $card,
            $response->conversationUser instanceof AgentParticipant ? $response->conversationUser : null,
        ));
    }
}
