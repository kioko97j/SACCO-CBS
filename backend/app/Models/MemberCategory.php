<?php

namespace App\Models;

class MemberCategory extends BaseModel
{
    protected $table = 'member_categories';

    protected static ?string $auditModule = 'Membership';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
