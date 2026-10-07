<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.github.app_id', '12345');
    config()->set('converse.connections.github.private_key', githubPrivateKey());

    $this->driver = Converse::connection('github');
});

it('normalizes an issue comment into a message event', function (): void {
    githubFake();

    [$event] = iterator_to_array($this->driver->events(payload('github/issue_comment')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Any update on this?')
        ->and($event->user()->id())->toBe('janedoe')
        ->and($event->user()->username())->toBe('janedoe')
        ->and($event->user()->isBot())->toBeFalse()
        ->and($event->user()->isSelf())->toBeFalse()
        ->and($event->thread()->channel()->id())->toBe('laravel/converse')
        ->and($event->thread()->id())->toBe('42')
        ->and($event->id())->toBe('comment:5001')
        ->and($event->eventId())->toBe('created:laravel/converse:comment:5001')
        ->and($event->isMention())->toBeFalse()
        ->and($event->isEdited())->toBeFalse()
        ->and($event->sentAt()->format('Y-m-d H:i'))->toBe('2026-01-02 09:00');
});

it('normalizes a newly opened issue into a message event for its body', function (): void {
    githubFake();

    [$event] = iterator_to_array($this->driver->events(payload('github/issue_opened')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('It happens on every release.')
        ->and($event->id())->toBe('issue:42')
        ->and($event->thread()->id())->toBe('42');
});

it('normalizes a pull request review comment into its own review thread', function (): void {
    githubFake();

    [$event] = iterator_to_array($this->driver->events(payload('github/review_comment')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->thread()->id())->toBe('17:review:7001')
        ->and($event->id())->toBe('review_comment:7002')
        ->and($event->isMention())->toBeTrue();
});

it('threads a fresh review comment under itself', function (): void {
    githubFake();

    $payload = payload('github/review_comment');
    unset($payload['comment']['in_reply_to_id']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->thread()->id())->toBe('17:review:7002');
});

it('detects mentions of the app slug with a login boundary', function (): void {
    githubFake();

    $payload = payload('github/issue_comment');
    $payload['comment']['body'] = 'Hey @CONVERSE[bot] can you look?';

    [$mention] = iterator_to_array($this->driver->events($payload));

    $payload['comment']['body'] = 'Hey @converse can you look?';

    [$handle] = iterator_to_array($this->driver->events($payload));

    $payload['comment']['body'] = 'Hey @converse-staging can you look?';

    [$other] = iterator_to_array($this->driver->events($payload));

    $payload['comment']['body'] = 'Mail support@converse.example instead.';

    [$address] = iterator_to_array($this->driver->events($payload));

    expect($mention->isMention())->toBeTrue()
        ->and($handle->isMention())->toBeTrue()
        ->and($other->isMention())->toBeFalse()
        ->and($address->isMention())->toBeFalse();
});

it('caches the bot login across driver instances', function (): void {
    githubFake();

    $payload = payload('github/issue_comment');
    $payload['comment']['user'] = ['login' => 'converse[bot]', 'type' => 'Bot'];

    [$own] = iterator_to_array($this->driver->events($payload));
    [$again] = iterator_to_array(githubApp()->events($payload));

    expect($own->user()->isSelf())->toBeTrue()
        ->and($own->user()->isBot())->toBeTrue()
        ->and($again->user()->isSelf())->toBeTrue();

    Http::assertSentCount(1);
});

it('refuses to normalize comments when the app cannot be resolved', function (): void {
    githubFake(['*/app' => Http::response([])]);

    expect(fn (): array => iterator_to_array($this->driver->events(payload('github/issue_comment'))))
        ->toThrow(DriverException::class, 'Unable to resolve the GitHub App the bot comments as.');
});

it('normalizes an edited comment into a message updated event', function (): void {
    githubFake();

    $payload = payload('github/issue_comment');
    $payload['action'] = 'edited';
    $payload['comment']['updated_at'] = '2026-01-02T09:30:00Z';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message()->isEdited())->toBeTrue()
        ->and($event->message()->editedAt()->format('Y-m-d H:i'))->toBe('2026-01-02 09:30')
        ->and($event->thread()->id())->toBe('42');
});

it('normalizes a deleted comment into a message deleted event', function (): void {
    githubFake();

    $this->travelTo('2026-03-04 15:00:00');

    $payload = payload('github/issue_comment');
    $payload['action'] = 'deleted';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('comment:5001')
        ->and($event->user()->id())->toBe('janedoe')
        ->and($event->deletedAt()->format('Y-m-d H:i'))->toBe('2026-03-04 15:00');
});

it('ignores GitHub deliveries it does not handle', function (): void {
    githubFake();

    $comment = payload('github/issue_comment');

    expect(iterator_to_array($this->driver->events(['zen' => 'Keep it logically awesome.'])))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events([...$comment, 'action' => 'labeled', 'comment' => []])))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events([...$comment, 'action' => 'pinned'])))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events([...$comment, 'issue' => ['title' => 'No number']])))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events([...payload('github/issue_opened'), 'action' => 'closed'])))->toBeEmpty();
});

it('ignores an edit that left the issue or pull request body alone', function (): void {
    githubFake();

    $opened = payload('github/issue_opened');

    expect(iterator_to_array($this->driver->events([...$opened, 'action' => 'edited', 'changes' => ['title' => ['from' => 'Old title']]])))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events([
            ...$opened,
            'action' => 'edited',
            'changes' => ['body' => ['from' => 'Old body']],
            'review' => ['id' => 9001, 'body' => 'Looks good.'],
        ])))->toBeEmpty();
});

it('gives every edit of one comment its own event identifier', function (): void {
    githubFake();

    $payload = payload('github/issue_comment');
    $payload['action'] = 'edited';
    $payload['changes'] = ['body' => ['from' => 'Any update?']];

    $payload['comment']['updated_at'] = '2026-01-02T09:30:00Z';
    [$first] = iterator_to_array($this->driver->events($payload));

    $payload['comment']['updated_at'] = '2026-01-02T09:45:00Z';
    [$second] = iterator_to_array($this->driver->events($payload));

    expect($first->eventId())->toBe('edited:laravel/converse:comment:5001:2026-01-02T09:30:00Z')
        ->and($second->eventId())->not->toBe($first->eventId());
});

it('scopes event identifiers to the repository so equal issue numbers never collide', function (): void {
    githubFake();

    $opened = payload('github/issue_opened');

    [$first] = iterator_to_array($this->driver->events($opened));
    [$second] = iterator_to_array($this->driver->events([...$opened, 'repository' => ['full_name' => 'laravel/framework']]));

    expect($first->eventId())->toBe('created:laravel/converse:issue:42')
        ->and($second->eventId())->toBe('created:laravel/framework:issue:42');
});

it('reads a webhook delivered as form data', function (): void {
    githubFake();

    [$event] = iterator_to_array($this->driver->events(['payload' => json_encode(payload('github/issue_comment'))]));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->id())->toBe('comment:5001');
});

it('normalizes a newly opened pull request into a message event for its body', function (): void {
    githubFake();

    $payload = payload('github/issue_opened');
    $payload['pull_request'] = [...$payload['issue'], 'number' => 17, 'body' => 'Adds the GitHub driver.'];
    unset($payload['issue']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Adds the GitHub driver.')
        ->and($event->id())->toBe('issue:17')
        ->and($event->thread()->id())->toBe('17');
});

it('normalizes an edited issue body into a message updated event', function (): void {
    githubFake();

    $payload = payload('github/issue_opened');
    $payload['action'] = 'edited';
    $payload['changes'] = ['body' => ['from' => 'It happens sometimes.']];
    $payload['issue']['updated_at'] = '2026-01-01T11:00:00Z';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message()->id())->toBe('issue:42')
        ->and($event->message()->isEdited())->toBeTrue();
});

it('normalizes a deleted issue into a message deleted event for its body', function (): void {
    githubFake();

    [$event] = iterator_to_array($this->driver->events([...payload('github/issue_opened'), 'action' => 'deleted']));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('issue:42');
});

it('ignores a review comment without a pull request number', function (): void {
    githubFake();

    $payload = payload('github/review_comment');
    $payload['pull_request'] = ['title' => 'No number'];

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
});
