<?php

namespace App\Models;

class GroupApportionment extends BaseModel
{
    protected $table = 'group_apportionments';

    protected static ?string $auditModule = 'Micro-credit';

    protected $casts = ['lines' => 'array', 'business_date' => 'date:Y-m-d'];

    public function group()
    {
        return $this->belongsTo(MemberGroup::class, 'member_group_id');
    }
}
