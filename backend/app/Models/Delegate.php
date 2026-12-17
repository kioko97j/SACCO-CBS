<?php

namespace App\Models;

class Delegate extends BaseModel
{
    protected $table = 'delegates';

    protected static ?string $auditModule = 'Registry';

    protected $casts = ['elected_on' => 'date:Y-m-d', 'term_ends' => 'date:Y-m-d', 'is_locked' => 'boolean'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }
}
