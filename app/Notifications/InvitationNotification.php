<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class InvitationNotification extends ResetPasswordNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $days = (int) round(config('auth.passwords.invitations.expire') / 1440);

        return (new MailMessage)
            ->subject('Your '.config('app.name').' account')
            ->greeting("Hello {$notifiable->name},")
            ->line('An account has been created for you. Choose a password to start using it.')
            ->action('Set password', $this->url($notifiable))
            ->line("This link expires in {$days} days.");
    }
}
