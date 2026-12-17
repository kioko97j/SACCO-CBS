<?php

namespace App\Models;

class MemberFile extends BaseModel
{
    protected $table = 'member_files';

    protected static ?string $auditModule = 'Registry';

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function movements()
    {
        return $this->hasMany(FileMovement::class)->latest('id');
    }
}
