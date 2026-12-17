<?php

namespace App\Models;

class ContributionChange extends BaseModel
{
    protected $table = 'contribution_changes';

    protected static ?string $auditModule = 'BOSA Deposits';

    protected $casts = [
        'effective_date' => 'date',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
