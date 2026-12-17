<?php

namespace App\Models;

class MemberDocument extends BaseModel
{
    protected $table = 'member_documents';

    protected static ?string $auditModule = 'Membership';

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
