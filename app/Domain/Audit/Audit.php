<?php

namespace App\Domain\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Revizija pristupa i promjena sa starim i novim vrijednostima, razlogom i korisnikom (codex 3).
 * Osjetljiva polja se ne upisuju u revizijski zapis u čistom obliku.
 */
class Audit
{
    private const REDACTED_KEYS = ['password', 'two_factor_secret', 'two_factor_recovery_codes', 'config_encrypted', 'text', 'remember_token'];

    public function record(string $action, ?Model $subject = null, ?array $old = null, ?array $new = null, ?string $reason = null, ?int $userId = null): AuditLog
    {
        $request = request();
        $user = $userId ? null : Auth::user();

        return AuditLog::create([
            'organization_id' => $subject?->getAttribute('organization_id') ?? $user?->organization_id,
            'user_id' => $userId ?? $user?->id,
            'action' => $action,
            'auditable_type' => $subject ? $subject::class : null,
            'auditable_id' => $subject?->getKey(),
            'old_values' => $old ? $this->redact($old) : null,
            'new_values' => $new ? $this->redact($new) : null,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** Bilježi promjenu modela: samo polja koja su se stvarno promijenila. */
    public function changed(string $action, Model $subject, ?string $reason = null): ?AuditLog
    {
        $dirty = $subject->getDirty();
        if ($dirty === []) {
            return null;
        }
        $old = array_intersect_key($subject->getOriginal(), $dirty);

        return $this->record($action, $subject, $old, $dirty, $reason);
    }

    private function redact(array $values): array
    {
        foreach (self::REDACTED_KEYS as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = '[skriveno]';
            }
        }

        return $values;
    }
}
