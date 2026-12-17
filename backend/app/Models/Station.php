<?php

namespace App\Models;

class Station extends BaseModel
{
    protected $table = 'stations';

    protected static ?string $auditModule = 'Registry';

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }
}
