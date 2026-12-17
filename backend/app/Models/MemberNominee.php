<?php

namespace App\Models;

class MemberNominee extends BaseModel
{
    protected $table = 'member_nominees';

    protected static ?string $auditModule = 'Membership';

    protected $casts = [
        'date_of_birth' => 'date',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
