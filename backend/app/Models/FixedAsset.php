<?php

namespace App\Models;

class FixedAsset extends BaseModel
{
    protected $table = 'fixed_assets';

    protected static ?string $auditModule = 'Fixed Assets';

    protected $casts = [
        'acquisition_date' => 'date',
        'disposal_date' => 'date',
        'last_depreciation_date' => 'date',
        'last_verified_at' => 'date',
    ];

    public function category()
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function custodian()
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }
}
