<?php

namespace App\Models;

class ShareTransfer extends BaseModel
{
    protected $table = 'share_transfers';

    protected static ?string $auditModule = 'Share Capital';

    public function fromMember()
    {
        return $this->belongsTo(Member::class, 'from_member_id');
    }

    public function toMember()
    {
        return $this->belongsTo(Member::class, 'to_member_id');
    }
}
