<?php

declare(strict_types=1);

namespace Workbench\App\Notifications;

use Illuminate\Notifications\Notification;
use Laravel\Converse\Attachment;
use Laravel\Converse\Notifications\ConverseChannel;
use Laravel\Converse\Notifications\ConverseMessage;

final class DemoNotification extends Notification
{
    public function __construct(protected string $body) {}

    /**
     * @return array<int, class-string>
     */
    public function via(object $notifiable): array
    {
        return [ConverseChannel::class];
    }

    public function toConverse(object $notifiable): ConverseMessage
    {
        return ConverseMessage::make($this->body)->attach(
            Attachment::fromContent("Converse demo receipt\n", 'receipt.txt', 'text/plain'),
        );
    }
}
