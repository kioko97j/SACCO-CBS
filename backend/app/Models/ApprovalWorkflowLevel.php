<?php

namespace App\Models;

class ApprovalWorkflowLevel extends BaseModel
{
    protected $table = 'approval_workflow_levels';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'insider_only' => 'boolean',
    ];

    public function workflow()
    {
        return $this->belongsTo(ApprovalWorkflow::class, 'approval_workflow_id');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}
