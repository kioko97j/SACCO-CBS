<?php

namespace App\Models;

class Branch extends BaseModel
{
    protected $table = 'branches';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function cashGl()
    {
        return $this->belongsTo(GlAccount::class, 'cash_gl_id');
    }
}
