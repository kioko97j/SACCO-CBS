<?php

namespace App\Models;

class ApprovalAction extends BaseModel
{
    protected $table = 'approval_actions';

    protected static ?string $auditModule = 'Approvals';

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
