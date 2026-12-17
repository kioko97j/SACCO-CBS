<?php

namespace App\Models;

class MemberExit extends BaseModel
{
    protected $table = 'member_exits';

    protected static ?string $auditModule = 'Membership';

    protected $casts = [
        'notice_date' => 'date',
        'earliest_exit_date' => 'date',
        'computation' => 'array',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
