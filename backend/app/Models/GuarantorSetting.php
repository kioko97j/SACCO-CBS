<?php

namespace App\Models;

class GuarantorSetting extends BaseModel
{
    protected $table = 'guarantor_settings';

    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'acceptance_channels' => 'array',
        'allow_substitution' => 'boolean',
    ];
}
