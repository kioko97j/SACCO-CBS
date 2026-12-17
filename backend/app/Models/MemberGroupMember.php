<?php

namespace App\Models;

class MemberGroupMember extends BaseModel
{
    protected $table = 'member_group_members';

    protected static ?string $auditModule = 'Micro-credit';

    protected $casts = ['joined_on' => 'date:Y-m-d', 'is_active' => 'boolean'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }
}
