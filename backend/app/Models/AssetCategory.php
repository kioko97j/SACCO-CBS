<?php

namespace App\Models;

class AssetCategory extends BaseModel
{
    protected $table = 'asset_categories';

    protected static ?string $auditModule = 'Fixed Assets';

    protected $casts = [
        'is_land' => 'boolean',
    ];
}
