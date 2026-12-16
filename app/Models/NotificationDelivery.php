<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened to each outgoing message. "Sent" means the mail server accepted it. */
class NotificationDelivery extends Model
{
    protected $fillable = ['notification_id', 'user_id', 'channel', 'status', 'error', 'sent_at'];

    protected $attributes = ['status' => 'queued', 'error' => null, 'sent_at' => null];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
