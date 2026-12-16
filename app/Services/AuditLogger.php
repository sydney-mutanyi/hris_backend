<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogger
{
    private const SECRET_KEYS = ['password', 'password_confirmation', 'current_password', 'token', 'remember_token'];

    public function record(
        string $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        ?User $actor = null,
    ): AuditLog {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::create([
            'user_id' => ($actor ?? auth()->user())?->getKey(),
            'action' => $action,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'old_values' => $this->scrub($old),
            'new_values' => $this->scrub($new),
            'ip_address' => $request?->ip(),
            'user_agent' => Str::limit((string) $request?->userAgent(), 250, '') ?: null,
        ]);
    }

    private function scrub(?array $values): ?array
    {
        return $values === null ? null : array_diff_key($values, array_flip(self::SECRET_KEYS));
    }
}
