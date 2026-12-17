<?php

namespace App\Models;

class SalaryPeriod extends BaseModel
{
    protected $table = 'salary_periods';

    protected static ?string $auditModule = 'Human Resources';

    protected $casts = ['filters' => 'array', 'processed_at' => 'datetime', 'closed_at' => 'datetime'];

    protected $appends = ['label'];

    protected static function booted(): void
    {
        static::updating(function (self $p) {
            if ($p->getOriginal('status') === 'closed') {
                throw new \App\Exceptions\BusinessException('This salary period is closed and can no longer be changed.');
            }
        });
        static::deleting(function (self $p) {
            if ($p->status !== 'open') {
                throw new \App\Exceptions\BusinessException('Only an open, unprocessed salary period can be deleted.');
            }
        });
    }

    public function getLabelAttribute(): string
    {
        return date('F', mktime(0, 0, 0, $this->month, 1)).' '.$this->year;
    }
}
