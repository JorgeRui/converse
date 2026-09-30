<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\InteractsWithTime;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Contracts\ApprovalStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Thread;

class DatabaseApprovalStore implements ApprovalStore
{
    use InteractsWithTime;

    public function put(string $token, ApprovalContinuation $continuation, int $seconds): void
    {
        $thread = Thread::decode($continuation->threadId(), bot: $continuation->bot());

        $this->firstOrCreateThreadRow($thread, ThreadType::fromDirectMessage($continuation->message()->isDirectMessage()));

        $this->transaction(function () use ($thread, $token, $continuation, $seconds): void {
            $threadRow = $this->threadQuery($thread)->lockForUpdate()->sole();

            $approvals = $this->unexpired($threadRow)
                ->map(fn (PausedApproval $approval): PausedApproval => $approval->withoutAwaitingReply())
                ->put($token, new PausedApproval(
                    continuation: $this->encrypt($continuation),
                    user: $continuation->user(),
                    expiresAt: $this->availableAt($seconds),
                ));

            $this->save($threadRow, $approvals);
        });
    }

    public function pendingFor(Thread $thread): ?string
    {
        $threadRow = $this->threadQuery($thread)->first();

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        return $this->unexpired($threadRow)
            ->filter(fn (PausedApproval $approval): bool => $approval->isAwaitingReply())
            ->keys()
            ->first();
    }

    public function consume(string $token, Thread $thread, string $user): ?ApprovalContinuation
    {
        return $this->transaction(function () use ($token, $thread, $user): ?ApprovalContinuation {
            $threadRow = $this->lockedThreadRow($thread);

            if (! $threadRow instanceof ThreadModel) {
                return null;
            }

            $approvals = $this->unexpired($threadRow);
            $approval = $approvals->get($token);

            if (! $approval instanceof PausedApproval || ! $approval->canBeDecidedBy($user)) {
                $this->forgetExpired($threadRow, $approvals);

                return null;
            }

            $this->save($threadRow, $approvals->except([$token]));

            return $this->decrypt($token, $approval->continuation());
        });
    }

    /**
     * @return Collection<string, PausedApproval>
     */
    protected function unexpired(ThreadModel $threadRow): Collection
    {
        return Collection::make($threadRow->pending_approvals)
            ->reject(fn (PausedApproval $approval): bool => $approval->isExpired());
    }

    /**
     * @param  Collection<string, PausedApproval>  $unexpired
     */
    protected function forgetExpired(ThreadModel $threadRow, Collection $unexpired): void
    {
        if ($unexpired->count() === ($threadRow->pending_approvals?->count() ?? 0)) {
            return;
        }

        $this->save($threadRow, $unexpired);
    }

    /**
     * @param  Collection<string, PausedApproval>  $approvals
     */
    protected function save(ThreadModel $threadRow, Collection $approvals): void
    {
        $threadRow->forceFill(['pending_approvals' => $approvals->isEmpty() ? null : $approvals])->save();
    }

    protected function encrypt(ApprovalContinuation $continuation): string
    {
        return ConverseManager::threadModel()::currentEncrypter()->encrypt($continuation);
    }

    protected function decrypt(string $token, string $payload): ApprovalContinuation
    {
        $continuation = ConverseManager::threadModel()::currentEncrypter()->decrypt($payload);

        if (! $continuation instanceof ApprovalContinuation) {
            throw new ShouldNotHappenException("Approval [{$token}] holds no continuation.");
        }

        return $continuation;
    }

    protected function lockedThreadRow(Thread $thread): ?ThreadModel
    {
        return $this->threadQuery($thread)->lockForUpdate()->first();
    }

    protected function firstOrCreateThreadRow(Thread $thread, ThreadType $type): void
    {
        ConverseManager::threadModel()::query()->firstOrCreate($this->threadAttributes($thread), ['type' => $type]);
    }

    /**
     * @return Builder<ThreadModel>
     */
    protected function threadQuery(Thread $thread): Builder
    {
        return ConverseManager::threadModel()::query()->where($this->threadAttributes($thread));
    }

    /**
     * @return array<string, string>
     */
    protected function threadAttributes(Thread $thread): array
    {
        return [
            'bot' => $thread->bot() ?? '',
            'connection' => $thread->connection(),
            'external_id' => $thread->externalId(),
        ];
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function transaction(Closure $callback): mixed
    {
        return ConverseManager::threadModel()::query()->getConnection()->transaction($callback);
    }
}
