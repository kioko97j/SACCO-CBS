<?php

namespace App\Models;

class Account extends BaseModel
{
    protected static ?string $auditModule = 'Accounts';

    protected $appends = ['available_balance', 'product_name'];

    protected $casts = [
        'opened_at' => 'date',
        'closed_at' => 'date',
        'target_date' => 'date',
        'last_transaction_at' => 'datetime',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function transactions()
    {
        return $this->hasMany(AccountTransaction::class);
    }

    public function holds()
    {
        return $this->hasMany(AccountHold::class);
    }

    public function product()
    {
        return match ($this->product_type) {
            'share' => $this->belongsTo(ShareProduct::class, 'product_id'),
            'deposit' => $this->belongsTo(DepositProduct::class, 'product_id'),
            default => $this->belongsTo(SavingsProduct::class, 'product_id'),
        };
    }

    public function productModel(): ShareProduct|DepositProduct|SavingsProduct|null
    {
        return match ($this->product_type) {
            'share' => ShareProduct::find($this->product_id),
            'deposit' => DepositProduct::find($this->product_id),
            default => SavingsProduct::find($this->product_id),
        };
    }

    public function getProductNameAttribute(): ?string
    {
        return $this->productModel()?->name;
    }

    /** Balance less holds, pledges (deposits) and minimum balance (savings). */
    public function getAvailableBalanceAttribute(): float
    {
        $min = $this->product_type === 'savings' ? (float) ($this->productModel()?->min_balance ?? 0) : 0;

        return round((float) $this->balance - (float) $this->hold_amount - (float) $this->pledged_amount - $min, 2);
    }

    public function glAccountId(): int
    {
        return (int) $this->productModel()->gl_account_id;
    }
}
