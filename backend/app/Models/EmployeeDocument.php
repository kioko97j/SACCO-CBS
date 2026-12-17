<?php

namespace App\Models;

class EmployeeDocument extends BaseModel
{
    protected $table = 'employee_documents';

    protected static ?string $auditModule = 'Human Resources';
}
