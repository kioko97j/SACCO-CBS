<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use Auditable, HasApiTokens, HasFactory, Notifiable;

    protected static ?string $auditModule = 'System Administration';

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'two_factor_code', 'password_history'];

    protected $permissionCache = null;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_system_admin' => 'boolean',
            'must_change_password' => 'boolean',
            'two_factor_enabled' => 'boolean',
            'password_history' => 'array',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'two_factor_expires_at' => 'datetime',
        ];
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    /** All permission codes granted through the user's roles. */
    public function permissionCodes(): array
    {
        if ($this->permissionCache !== null) {
            return $this->permissionCache;
        }
        if ($this->is_system_admin) {
            return $this->permissionCache = Permission::pluck('code')->all();
        }

        return $this->permissionCache = Permission::query()
            ->whereIn('id', fn ($q) => $q->select('permission_id')->from('permission_role')
                ->whereIn('role_id', fn ($q2) => $q2->select('role_id')->from('role_user')->where('user_id', $this->id)))
            ->pluck('code')->all();
    }

    public function hasPermission(string ...$codes): bool
    {
        $mine = $this->permissionCodes();
        foreach ($codes as $code) {
            if (in_array($code, $mine, true)) {
                return true;
            }
        }

        return false;
    }

    public function roleIds(): array
    {
        return $this->roles()->pluck('roles.id')->all();
    }

    /** Highest per-transaction limit across the user's roles for a transaction type. */
    public function limitFor(string $type): array
    {
        $limits = RoleLimit::whereIn('role_id', $this->roleIds())->where('transaction_type', $type)->get();

        return [
            'per_transaction' => (float) $limits->max('per_transaction_limit'),
            'daily' => (float) $limits->max('daily_limit'),
        ];
    }
}
