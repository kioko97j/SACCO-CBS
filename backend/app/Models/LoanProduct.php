<?php

namespace App\Models;

class LoanProduct extends BaseModel
{
    protected $table = 'loan_products';

    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'eligible_categories' => 'array',
        'purpose_codes' => 'array',
        'repayment_channels' => 'array',
        'allocation_order' => 'array',
        'collateral_types' => 'array',
        'charge_codes' => 'array',
        'disbursement_channels' => 'array',
        'active_from' => 'date',
        'active_to' => 'date',
        'require_full_shares' => 'boolean',
        'block_if_arrears' => 'boolean',
        'crb_check' => 'boolean',
        'requires_guarantors' => 'boolean',
        'self_guarantee' => 'boolean',
        'allow_fd_lien' => 'boolean',
        'allow_topup' => 'boolean',
        'is_active' => 'boolean',
    ];
}
