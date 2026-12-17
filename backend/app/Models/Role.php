<?php

namespace App\Models;

class Role extends BaseModel
{
    protected $table = 'roles';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public function permissions()
    {
        return $this->belongsToMany(Permission::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class);
    }

    public function limits()
    {
        return $this->hasMany(RoleLimit::class, 'role_id');
    }
}
