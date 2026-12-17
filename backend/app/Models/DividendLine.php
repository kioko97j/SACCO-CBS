<?php

namespace App\Models;

class DividendLine extends BaseModel
{
    protected $table = 'dividend_lines';

    protected static ?string $auditModule = 'Dividends';

    protected $casts = [
        'deduction_details' => 'array',
    ];

    public function run()
    {
        return $this->belongsTo(DividendRun::class, 'dividend_run_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
