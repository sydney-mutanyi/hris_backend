<?php

namespace App\Notifications;

use App\Models\NotificationDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * In-app at once; email through the queue when the recipient wants it. Messages
 * carry no confidential detail: the reader opens the record to see it.
 */
class AppNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Set per recipient from their preferences. */
    public bool $email = true;

    public function __construct(
        public readonly string $category,
        public readonly string $title,
        public readonly string $body,
        public readonly string $link,
        public readonly ?string $event = null,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->email && $notifiable->email !== null ? ['database', 'mail'] : ['database'];
    }

    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'category' => $this->category,
            'event' => $this->event,
            'title' => $this->title,
            'body' => $this->body,
            'link' => $this->link,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title)
            ->greeting("Hello {$notifiable->name},")
            ->line($this->body)
            ->action('Open', rtrim(config('app.frontend_url'), '/').$this->link);
    }

    /** Called by the queue once every attempt has failed. */
    public function failed(Throwable $e): void
    {
        NotificationDelivery::query()
            ->where(['notification_id' => $this->id, 'channel' => 'mail'])
            ->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 480)]);
    }
}
