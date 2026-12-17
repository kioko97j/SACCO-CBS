<?php

namespace App\Models;

class MemberGroup extends BaseModel
{
    protected $table = 'member_groups';

    protected static ?string $auditModule = 'Micro-credit';

    protected $casts = ['registration_date' => 'date:Y-m-d'];

    public function members()
    {
        return $this->hasMany(MemberGroupMember::class);
    }

    public function officer()
    {
        return $this->belongsTo(CreditOfficer::class, 'credit_officer_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
