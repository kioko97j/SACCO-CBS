<?php

namespace App\Models;

class ChargeWaiver extends BaseModel
{
    protected $table = 'charge_waivers';

    protected static ?string $auditModule = 'Fees & Charges';

    public function charge()
    {
        return $this->belongsTo(Charge::class, 'charge_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
