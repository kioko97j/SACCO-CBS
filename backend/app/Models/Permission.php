<?php

namespace App\Models;

class Permission extends BaseModel
{
    protected $table = 'permissions';

    protected static ?string $auditModule = 'System Administration';
}
