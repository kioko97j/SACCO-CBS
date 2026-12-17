<?php

namespace App\Models;

class Insurer extends BaseModel
{
    protected $table = 'insurers';

    protected static ?string $auditModule = 'Loans';
}
