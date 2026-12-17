<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/**
 * Immutable audit trail: every create / update / delete is logged with user, IP and before/after values.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => $m->writeAudit('created', null, $m->auditableAttributes($m->getAttributes())));
        static::updated(function ($m) {
            $changes = $m->auditableAttributes($m->getChanges());
            unset($changes['updated_at']);
            if (! $changes) {
                return;
            }
            $old = array_intersect_key($m->getOriginal(), $changes);
            $m->writeAudit('updated', $m->auditableAttributes($old), $changes);
        });
        static::deleted(fn ($m) => $m->writeAudit('deleted', $m->auditableAttributes($m->getAttributes()), null));
    }

    protected function auditableAttributes(array $attrs): array
    {
        $hidden = array_merge($this->getHidden(), ['password', 'secrets', 'pin_hash', 'remember_token', 'two_factor_code', 'otp_code']);

        return array_diff_key($attrs, array_flip($hidden));
    }

    public function writeAudit(string $event, ?array $old, ?array $new, ?string $description = null): void
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests() && ! auth()->check() && config('cbs.skip_console_audit', true)) {
            return; // seeders / migrations
        }
        $request = request();
        AuditLog::create([
            'user_id' => staff_id(),
            'event' => $event,
            'module' => static::$auditModule ?? class_basename(static::class),
            'auditable_type' => class_basename(static::class),
            'auditable_id' => $this->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'description' => $description,
            'ip_address' => $request?->ip(),
            'user_agent' => substr((string) $request?->userAgent(), 0, 250),
        ]);
    }
}
