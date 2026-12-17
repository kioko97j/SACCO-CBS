<?php

namespace App\Models;

class Loan extends BaseModel
{
    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'appraisal' => 'array',
        'is_insider' => 'boolean',
        'is_restructured' => 'boolean',
        'application_date' => 'date',
        'approval_date' => 'date',
        'disbursement_date' => 'date',
        'first_due_date' => 'date',
        'maturity_date' => 'date',
        'closed_date' => 'date',
        'last_payment_date' => 'date',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function product()
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    public function schedules()
    {
        return $this->hasMany(LoanSchedule::class)->orderBy('installment_no');
    }

    public function transactions()
    {
        return $this->hasMany(LoanTransaction::class);
    }

    public function guarantors()
    {
        return $this->hasMany(LoanGuarantor::class);
    }

    public function collaterals()
    {
        return $this->hasMany(LoanCollateral::class);
    }

    public function recoveryActions()
    {
        return $this->hasMany(RecoveryAction::class);
    }

    public function officer()
    {
        return $this->belongsTo(User::class, 'officer_id');
    }

    public function totalOutstanding(): float
    {
        return round((float) $this->principal_balance + (float) $this->interest_balance + (float) $this->penalty_balance + (float) $this->insurance_balance, 2);
    }
}
