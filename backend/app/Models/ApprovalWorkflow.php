<?php

namespace App\Models;

class ApprovalWorkflow extends BaseModel
{
    protected $table = 'approval_workflows';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function levels()
    {
        return $this->hasMany(ApprovalWorkflowLevel::class, 'approval_workflow_id');
    }
}
