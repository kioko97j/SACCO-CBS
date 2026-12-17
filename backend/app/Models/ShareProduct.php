<?php

namespace App\Models;

class ShareProduct extends BaseModel
{
    protected $table = 'share_products';

    protected static ?string $auditModule = 'Share Capital';

    protected $casts = [
        'allow_installments' => 'boolean',
        'required_for_loan' => 'boolean',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];
}
