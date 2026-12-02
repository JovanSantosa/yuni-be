<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ActivityLogger
{
    private const SENSITIVE_KEYS = [
        'password',
        'current_password',
        'new_password',
        'password_confirmation',
        'remember_token',
        'token',
        'secret',
        'account_security_note',
        'private_key',
        'credentials',
    ];

    /**
     * Record an activity log entry safely without breaking the primary request flow.
     *
     * @param  array<string, mixed>|null  $properties
     */
    public function log(
        string $module,
        string $action,
        string $description,
        ?Model $subject = null,
        ?string $subjectLabel = null,
        ?string $branch = null,
        ?array $properties = null,
        ?User $actor = null,
    ): void {
        try {
            if (! Schema::hasTable('activity_logs')) {
                return;
            }

            $user = $actor ?? Auth::user();
            $req = app()->runningInConsole() ? null : request();

            $actorName = $user?->name
                ?? $user?->email
                ?? ($properties['attempted_email'] ?? null)
                ?? 'System';

            $resolvedBranch = $branch;
            if ($resolvedBranch === null && $subject !== null && isset($subject->branch)) {
                $resolvedBranch = (string) $subject->branch;
            }

            ActivityLog::create([
                'user_id' => $user?->id,
                'actor_name' => mb_substr((string) $actorName, 0, 120),
                'module' => mb_substr($module, 0, 40),
                'action' => mb_substr($action, 0, 60),
                'subject_type' => $subject ? get_class($subject) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $subjectLabel !== null ? mb_substr($subjectLabel, 0, 180) : null,
                'branch' => $resolvedBranch !== null && $resolvedBranch !== '' ? mb_substr($resolvedBranch, 0, 20) : null,
                'description' => mb_substr($description, 0, 500),
                'properties' => $properties ? $this->sanitizeArray($properties) : null,
                'ip_address' => $req?->ip(),
                'user_agent' => $req?->userAgent() ? mb_substr((string) $req->userAgent(), 0, 255) : null,
                'created_at' => now(),
            ]);

            $this->pruneExpiredIfDue();
        } catch (Throwable) {
            // Never disrupt user or POS operations if logging fails
        }
    }

    /**
     * Throttled cleanup of logs older than 6 months (works even without server cron).
     */
    public function pruneExpiredIfDue(): void
    {
        try {
            if (! Cache::add('activity_logs:auto_prune_lock', 1, now()->addHours(12))) {
                return;
            }

            ActivityLog::where('created_at', '<=', now()->subMonths(6))->delete();
        } catch (Throwable) {
            // Ignore cache/prune transient errors
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sanitizeArray(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = false;
            foreach (self::SENSITIVE_KEYS as $needle) {
                if (str_contains($lowerKey, $needle)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $sanitized[$key] = $value !== null && $value !== '' ? '***' : null;
            } elseif (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
