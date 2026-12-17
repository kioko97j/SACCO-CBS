<?php

namespace App\Models;

class Journal extends BaseModel
{
    protected $table = 'journals';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'transaction_date' => 'date',
        'value_date' => 'date',
        'attachments' => 'array',
    ];

    public function lines()
    {
        return $this->hasMany(JournalLine::class, 'journal_id');
    }

    public function maker()
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function checker()
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
