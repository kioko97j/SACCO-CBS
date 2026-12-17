<?php

namespace App\Models;

class GlAccount extends BaseModel
{
    protected $table = 'gl_accounts';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'is_header' => 'boolean',
        'is_control' => 'boolean',
        'allow_manual' => 'boolean',
        'is_active' => 'boolean',
        'is_liquid_asset' => 'boolean',
        'is_core_capital' => 'boolean',
    ];

    public function parent()
    {
        return $this->belongsTo(GlAccount::class, 'parent_id');
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class, 'gl_account_id');
    }
}
