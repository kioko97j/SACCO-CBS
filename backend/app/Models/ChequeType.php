<?php

namespace App\Models;

class ChequeType extends BaseModel
{
    protected $table = 'cheque_types';

    protected static ?string $auditModule = 'Cheques';
}
