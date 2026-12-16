<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the owner that someone else replaced their password. Never carries it. */
class PasswordReplacedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your password was reset')
            ->greeting("Hello {$notifiable->name},")
            ->line('HR or an administrator issued a temporary password for your account and signed you out.')
            ->line('If you did not expect this, contact HR straight away.');
    }
}
