<?php

namespace App\Models;

class JournalLine extends BaseModel
{
    protected $table = 'journal_lines';

    protected static ?string $auditModule = 'General Ledger';

    public $timestamps = false;

    public function journal()
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function glAccount()
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
