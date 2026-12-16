<?php

namespace App\Services;

use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Notifier
{
    /**
     * Sends after the surrounding transaction commits, once per active user.
     *
     * @param  iterable<User|null>  $users
     */
    public function send(iterable $users, AppNotification $template): void
    {
        $recipients = collect($users)->filter(fn (?User $u) => $u !== null && $u->is_active)->unique('id')->values();

        DB::afterCommit(function () use ($recipients, $template) {
            $optedOut = NotificationPreference::query()
                ->where('category', $template->category)->where('email', false)
                ->whereIn('user_id', $recipients->pluck('id'))
                ->pluck('user_id')->flip();

            foreach ($recipients as $user) {
                $notification = clone $template;
                $notification->id = (string) Str::uuid();
                $notification->email = $user->email !== null && ! $optedOut->has($user->id);

                if ($notification->email) {
                    NotificationDelivery::create([
                        'notification_id' => $notification->id, 'user_id' => $user->id, 'channel' => 'mail',
                    ]);
                }

                // A messaging fault must not undo or hide the action itself.
                rescue(fn () => $user->notify($notification));
            }
        });
    }
}
