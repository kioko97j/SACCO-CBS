<?php

namespace App\Models;

class CreditOfficer extends BaseModel
{
    protected $table = 'credit_officers';

    protected static ?string $auditModule = 'Micro-credit';
}
