<?php

declare(strict_types=1);

use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Notifications\ConverseChannel;
use Laravel\Converse\Notifications\ConverseMessage;
use Laravel\Converse\Notifications\DirectMessageRoute;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

beforeEach(function (): void {
    $this->fake = Converse::fake();
});

it('delivers notifications through direct messages', function (): void {
    $notifiable = new ConverseNotifiable(DirectMessageRoute::make('telegram', '12345'));

    $notifiable->notify(new ConverseTestNotification('Invoice paid'));

    $this->fake->assertDirectMessageSent('telegram', '12345', 'Invoice paid');
});

it('delivers notifications to existing threads', function (): void {
    $notifiable = new ConverseNotifiable(new ThreadId('slack', 'C123', '1700.1'));

    $notifiable->notify(new ConverseTestNotification(Card::make('Deploy complete')));

    $this->fake->assertSent(fn ($content, ThreadId $threadId): bool => $content instanceof Card
        && $threadId->connection === 'slack'
        && $threadId->channel === 'C123'
        && $threadId->thread === '1700.1');
});

it('delivers notifications through a thread resolved from a bot', function (): void {
    $thread = Converse::bot('support')->connection('slack')->thread('slack', 'C123', '1700.1');

    new ConverseNotifiable($thread)->notify(new ConverseTestNotification('Deploy complete'));

    $this->fake->assertSent(fn ($content, ThreadId $threadId): bool => $content === 'Deploy complete'
        && $threadId->channel === 'C123'
        && $threadId->thread === '1700.1');
});

it('delivers notification attachments', function (): void {
    $message = ConverseMessage::make('Your receipt')->attach(
        Attachment::fromContent('pdf-bytes', 'receipt.pdf'),
    );

    new ConverseNotifiable(new ThreadId('telegram', '12345'))
        ->notify(new ConverseTestNotification($message));

    expect($this->fake->sent)->toHaveCount(1)
        ->and($this->fake->sent[0]['attachments'])->toHaveCount(1)
        ->and($this->fake->sent[0]['attachments'][0]->name)->toBe('receipt.pdf');
});

it('supports on-demand direct message routes', function (): void {
    NotificationFacade::route('converse', DirectMessageRoute::make('telegram', '67890'))
        ->notify(new ConverseTestNotification('On demand'));

    $this->fake->assertDirectMessageSent('telegram', '67890', 'On demand');
});

it('does not send when the notifiable has no route', function (): void {
    (new ConverseNotifiable)->notify(new ConverseTestNotification('Ignored'));

    $this->fake->assertNothingSent();
});

class ConverseNotifiable
{
    use Notifiable;

    public function __construct(public DirectMessageRoute|Thread|ThreadId|null $converseRoute = null) {}

    public function routeNotificationForConverse(Notification $notification): DirectMessageRoute|Thread|ThreadId|null
    {
        return $this->converseRoute;
    }
}

class ConverseTestNotification extends Notification
{
    public function __construct(public Card|string|ConverseMessage $message) {}

    /**
     * @return array<int, class-string>
     */
    public function via(object $notifiable): array
    {
        return [ConverseChannel::class];
    }

    public function toConverse(object $notifiable): Card|string|ConverseMessage
    {
        return $this->message;
    }
}
