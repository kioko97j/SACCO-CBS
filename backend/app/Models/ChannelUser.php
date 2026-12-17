<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** Member self-service identity for the mobile app, USSD and member portal (Module 14). */
class ChannelUser extends Authenticatable
{
    use Auditable, HasApiTokens;

    protected static ?string $auditModule = 'Digital Channels';

    protected $guarded = ['id'];

    protected $hidden = ['pin_hash', 'password', 'otp_code', 'remember_token'];

    protected $casts = ['otp_expires_at' => 'datetime', 'last_login_at' => 'datetime'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }
}
