<?php

namespace App\Models;

class FileMovement extends BaseModel
{
    protected $table = 'file_movements';

    protected static ?string $auditModule = 'Registry';

    protected $casts = ['dispatched_at' => 'datetime', 'received_at' => 'datetime'];

    public function file()
    {
        return $this->belongsTo(MemberFile::class, 'member_file_id');
    }
}
