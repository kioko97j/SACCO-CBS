<?php

namespace App\Models;

class UnpayReason extends BaseModel
{
    protected $table = 'unpay_reasons';

    protected static ?string $auditModule = 'Cheques';
}
