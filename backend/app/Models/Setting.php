<?php

namespace App\Models;

class Setting extends BaseModel
{
    protected $table = 'settings';

    protected static ?string $auditModule = 'System Administration';
}
