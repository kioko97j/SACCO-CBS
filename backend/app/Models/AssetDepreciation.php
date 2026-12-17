<?php

namespace App\Models;

class AssetDepreciation extends BaseModel
{
    protected $table = 'asset_depreciation';

    protected static ?string $auditModule = 'Fixed Assets';

    protected $casts = [
        'period_date' => 'date',
    ];

    public function asset()
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
