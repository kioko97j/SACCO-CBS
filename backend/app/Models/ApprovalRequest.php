<?php

namespace App\Models;

class ApprovalRequest extends BaseModel
{
    protected $table = 'approval_requests';

    protected static ?string $auditModule = 'Approvals';

    protected $casts = [
        'payload' => 'array',
        'levels' => 'array',
        'is_insider' => 'boolean',
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function maker()
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function actions()
    {
        return $this->hasMany(ApprovalAction::class, 'approval_request_id');
    }
}
