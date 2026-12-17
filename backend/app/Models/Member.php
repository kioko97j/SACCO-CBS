<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends BaseModel
{
    use SoftDeletes;

    protected static ?string $auditModule = 'Membership';

    protected $appends = ['full_name'];

    protected $casts = [
        'date_of_birth' => 'date',
        'application_date' => 'date',
        'joined_date' => 'date',
        'exit_date' => 'date',
        'is_pep' => 'boolean',
        'is_staff' => 'boolean',
        'is_board_member' => 'boolean',
        'iprs_verified' => 'boolean',
        'marketing_consent' => 'boolean',
        'phone_changed_at' => 'datetime',
    ];

    public function getFullNameAttribute(): string
    {
        if (in_array($this->member_type, ['group', 'corporate']) && $this->group_name) {
            return $this->group_name;
        }

        return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
    }

    public function accounts()
    {
        return $this->hasMany(Account::class);
    }

    public function loans()
    {
        return $this->hasMany(Loan::class);
    }

    public function nominees()
    {
        return $this->hasMany(MemberNominee::class);
    }

    public function documents()
    {
        return $this->hasMany(MemberDocument::class);
    }

    public function guarantees()
    {
        return $this->hasMany(LoanGuarantor::class, 'guarantor_member_id');
    }

    public function employer()
    {
        return $this->belongsTo(Employer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function category()
    {
        return $this->belongsTo(MemberCategory::class, 'category_id');
    }

    public function fixedDeposits()
    {
        return $this->hasMany(FixedDeposit::class);
    }

    public function channelUser()
    {
        return $this->hasOne(ChannelUser::class);
    }

    public function account(string $type): ?Account
    {
        return $this->accounts()->where('product_type', $type)->where('status', '!=', 'closed')->orderBy('id')->first();
    }

    public function isInsider(): bool
    {
        return $this->is_staff || $this->is_board_member;
    }
}
