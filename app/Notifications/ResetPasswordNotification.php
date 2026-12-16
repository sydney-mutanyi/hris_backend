<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Encrypted on the queue because the payload carries a password token. */
class ResetPasswordNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your password')
            ->greeting("Hello {$notifiable->name},")
            ->line('We received a request to reset your password.')
            ->action('Reset password', $this->url($notifiable))
            ->line('This link expires in '.config('auth.passwords.users.expire').' minutes.')
            ->line('If you did not ask for this, you can ignore this email.');
    }

    protected function url(object $notifiable): string
    {
        // The token sits in the fragment so it never reaches web server logs.
        return rtrim(config('app.frontend_url'), '/').'/reset-password#'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);
    }
}
