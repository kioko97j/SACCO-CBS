<?php

namespace App\Models;

class RoleLimit extends BaseModel
{
    protected $table = 'role_limits';

    protected static ?string $auditModule = 'System Administration';

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}
