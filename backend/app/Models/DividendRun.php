<?php

namespace App\Models;

class DividendRun extends BaseModel
{
    protected $table = 'dividend_runs';

    protected static ?string $auditModule = 'Dividends';

    public function lines()
    {
        return $this->hasMany(DividendLine::class, 'dividend_run_id');
    }
}
