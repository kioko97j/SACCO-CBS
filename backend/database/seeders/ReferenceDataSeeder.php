<?php

namespace Database\Seeders;

use App\Models;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/** Initial SETUP data for every module (all editable by the System Administrator). */
class ReferenceDataSeeder extends Seeder
{
    protected function gl(string $code): int
    {
        return Models\GlAccount::where('code', $code)->value('id') ?? throw new \RuntimeException("GL {$code} missing");
    }

    public function run(): void
    {
        $today = Carbon::today();

        // ------------------------------------------------ Organisation
        $hq = Models\Branch::updateOrCreate(['code' => '01'], ['name' => 'Head Office - Nairobi', 'county' => 'Nairobi', 'type' => 'branch', 'cash_gl_id' => $this->gl('1010'), 'phone' => '0700000000', 'address' => 'Kenyatta Avenue, Nairobi', 'is_active' => true]);
        Models\Branch::updateOrCreate(['code' => '02'], ['name' => 'Nakuru Branch', 'county' => 'Nakuru', 'type' => 'branch', 'is_active' => true]);
        foreach ([['HQ', 'Head Office', 'branch'], ['CRD', 'Credit Department', 'department'], ['FIN', 'Finance & Administration', 'department'], ['FOSA', 'FOSA Operations', 'product_line']] as [$c, $n, $t]) {
            Models\CostCentre::updateOrCreate(['code' => $c], ['name' => $n, 'type' => $t, 'is_active' => true]);
        }
        for ($m = 1; $m <= 12; $m++) {
            $start = Carbon::create($today->year, $m, 1);
            Models\FinancialPeriod::updateOrCreate(['year' => $today->year, 'month' => $m], ['start_date' => $start, 'end_date' => $start->copy()->endOfMonth(), 'status' => 'open']);
        }
        foreach ([['01-01', "New Year's Day"], ['05-01', 'Labour Day'], ['06-01', 'Madaraka Day'], ['10-10', 'Mazingira Day'], ['10-20', 'Mashujaa Day'], ['12-12', 'Jamhuri Day'], ['12-25', 'Christmas Day'], ['12-26', 'Boxing Day']] as [$md, $name]) {
            Models\Holiday::updateOrCreate(['date' => "{$today->year}-{$md}"], ['name' => $name, 'recurring' => true]);
        }
        $lookups = [
            'id_type' => ['NID' => 'National ID', 'PP' => 'Passport', 'AID' => 'Alien ID', 'BC' => 'Birth Certificate (junior)'],
            'relationship' => ['SP' => 'Spouse', 'CH' => 'Child', 'PA' => 'Parent', 'SB' => 'Sibling', 'OT' => 'Other'],
            'occupation' => ['TCH' => 'Teacher', 'CS' => 'Civil Servant', 'NRS' => 'Nurse', 'FRM' => 'Farmer', 'BUS' => 'Business Person', 'ENG' => 'Engineer', 'POL' => 'Politician', 'MCH' => 'Money Changer'],
            'county' => ['NBO' => 'Nairobi', 'MSA' => 'Mombasa', 'KSM' => 'Kisumu', 'NKR' => 'Nakuru', 'KBU' => 'Kiambu', 'MKS' => 'Machakos', 'UGU' => 'Uasin Gishu', 'NYR' => 'Nyeri', 'MRU' => 'Meru', 'KAK' => 'Kakamega'],
            'document_type' => ['ID' => 'ID copy', 'KRA' => 'KRA PIN certificate', 'PHOTO' => 'photo', 'SIG' => 'signature', 'PAY' => 'Payslip', 'FORM' => 'Application form'],
            'loan_purpose' => ['DEV' => 'Development', 'EDU' => 'Education', 'BIZ' => 'Business', 'MED' => 'Medical', 'AGR' => 'Agriculture', 'ASSET' => 'Asset purchase'],
            'bank' => ['01' => 'KCB Bank', '11' => 'Co-operative Bank', '68' => 'Equity Bank', '03' => 'Absa Bank', '63' => 'Diamond Trust Bank'],
        ];
        foreach ($lookups as $type => $items) {
            foreach ($items as $code => $name) {
                Models\Lookup::updateOrCreate(['type' => $type, 'code' => $code], ['name' => $name, 'is_active' => true]);
            }
        }
        foreach ([['member', 'M', 6, 0], ['account', '', 7, 0], ['loan', 'LN', 6, 0], ['receipt', 'RCT', 7, 1], ['journal', 'JV', 8, 0], ['fd', 'FD', 6, 0], ['voucher', 'PV', 6, 0], ['asset', 'FA', 5, 0]] as [$k, $p, $pad, $br]) {
            Models\NumberSequence::firstOrCreate(['key' => $k], ['prefix' => $p, 'padding' => $pad, 'next_number' => 1, 'include_branch' => (bool) $br]);
        }

        // ------------------------------------------------ Settings (Setup screens per module)
        $S = [];
        $add = function (string $key, $value, string $type, string $label, ?string $desc = null) use (&$S) {
            $S[] = [$key, $value, $type, $label, $desc];
        };
        // Institution & EOD
        $add('institution.name', 'Ukulima Bora Sacco Society Ltd', 'string', 'Registered name');
        $add('institution.short_name', 'Ukulima Bora', 'string', 'Short name (SMS, receipts)');
        $add('institution.registration_no', 'CS/12345', 'string', 'Registration number');
        $add('institution.sasra_licence_no', 'SASRA/DT/001', 'string', 'SASRA licence number');
        $add('institution.licence_category', 'DT', 'string', 'Licence category', 'DT = Deposit-Taking (FOSA enabled); NWDT = Non-Withdrawable Deposit-Taking (BOSA only)');
        $add('institution.kra_pin', 'P000000000A', 'string', 'KRA PIN');
        $add('institution.address', 'P.O. Box 1000-00100, Nairobi', 'string', 'Postal address');
        $add('institution.phone', '0700000000', 'string', 'Phone');
        $add('institution.email', 'info@ukulimabora.co.ke', 'string', 'Email');
        $add('institution.financial_year_start_month', 1, 'number', 'Financial year starts (month 1-12)');
        $add('institution.base_currency', 'KES', 'string', 'Base currency');
        $add('institution.business_date', $today->toDateString(), 'date', 'Current business date', 'Advanced by End of Day processing');
        $add('eod.require_tills_closed', true, 'boolean', 'Require all tills closed before EOD');
        $add('eod.skip_non_working_days', true, 'boolean', 'Skip weekends and holidays when advancing the business date');
        // Security
        $add('security.password_min_length', 8, 'number', 'Minimum password length');
        $add('security.password_complexity', true, 'boolean', 'Require upper/lower/number/symbol');
        $add('security.password_expiry_days', 90, 'number', 'Password expiry (days, 0 = never)');
        $add('security.password_history', 5, 'number', 'Passwords remembered (no reuse)');
        $add('security.max_failed_attempts', 5, 'number', 'Failed logins before lockout');
        $add('security.lockout_minutes', 30, 'number', 'Lockout duration (minutes)');
        $add('security.session_timeout_minutes', 30, 'number', 'Idle session timeout (minutes)');
        $add('security.two_factor_required', false, 'boolean', 'Require SMS OTP at login for all staff');
        $add('security.allow_concurrent_sessions', false, 'boolean', 'Allow the same user on several devices');
        $add('security.setup_maker_checker', false, 'boolean', 'Setup changes need a second administrator', 'When on, every setup/settings change waits in the approval inbox');
        // Membership
        $add('membership.registration_fee', 1000, 'number', 'Registration (entrance) fee KES');
        $add('membership.require_fee_before_approval', true, 'boolean', 'Fee must be paid before approval');
        $add('membership.min_age', 18, 'number', 'Minimum age (adults)');
        $add('membership.max_nominees', 5, 'number', 'Maximum nominees');
        $add('membership.allocation_priority', ['shares', 'loan_arrears', 'deposits'], 'json', 'Default allocation of unspecified receipts', 'Order: shares, loan_arrears, deposits, savings');
        $add('membership.dormancy_months', 12, 'number', 'Months without activity before dormancy');
        $add('membership.exit_notice_days', 60, 'number', 'Withdrawal notice period (days)');
        $add('membership.exit_fee', 500, 'number', 'Exit / closure fee KES');
        $add('membership.high_risk_occupations', ['Politician', 'Money Changer'], 'json', 'High-risk occupations (AML)');
        $add('membership.high_risk_counties', [], 'json', 'High-risk counties (AML)');
        // GL
        $glMap = [
            'mpesa_paybill' => ['1110', 'M-Pesa Paybill (collections)'], 'mpesa_b2c' => ['1120', 'M-Pesa B2C (payouts)'], 'mpesa_suspense' => ['2510', 'M-Pesa suspense'],
            'registration_suspense' => ['2520', 'Registration fee suspense'], 'registration_income' => ['4130', 'Registration fee income'], 'excise_payable' => ['2420', 'Excise duty payable'],
            'wht_payable' => ['2410', 'Withholding tax payable'], 'insurance_payable' => ['2310', 'Loan insurance payable'], 'interest_suspense' => ['2550', 'Interest in suspense'],
            'teller_shortage' => ['5610', 'Teller shortages'], 'teller_excess' => ['4910', 'Teller excess'], 'provision_expense' => ['5510', 'Loan loss provision expense'],
            'loan_loss_provision' => ['1410', 'Allowance for loan losses'], 'bad_debts_recovered' => ['4300', 'Bad debts recovered'], 'retained_earnings' => ['3200', 'Retained earnings'],
            'dividends_payable' => ['2240', 'Dividends payable'], 'interest_on_deposits_payable' => ['2210', 'Interest on deposits payable'], 'interest_on_deposits_expense' => ['5010', 'Interest on deposits expense'],
            'savings_interest_expense' => ['5020', 'Savings interest expense'], 'savings_interest_payable' => ['2220', 'Savings interest payable'], 'member_refunds_payable' => ['2250', 'Member refunds payable'],
            'exit_fee_income' => ['4160', 'Exit fee income'], 'checkoff_clearing' => ['1510', 'Check-off clearing (receivable)'], 'checkoff_suspense' => ['2540', 'Check-off suspense'],
            'bank_suspense' => ['2530', 'Bank suspense'], 'asset_disposal' => ['4900', 'Gain/loss on disposal'], 'default_bank' => ['1101', 'Default bank account'],
            'mpesa_charges' => ['5310', 'M-Pesa transaction charges'],
        ];
        foreach ($glMap as $k => [$code, $label]) {
            $add("gl.{$k}", $this->gl($code), 'gl', $label);
        }
        // Loans / guarantors
        $add('loans.early_repayment_fee_percent', 0, 'number', 'Early full repayment fee (% of principal)');
        $add('loans.one_third_rule', true, 'boolean', 'Apply the one-third net pay rule in appraisal');
        // M-Pesa
        $add('mpesa.simulation_mode', true, 'boolean', 'Simulation mode (no calls to Safaricom)', 'Turn off only after production credentials are configured and URLs registered');
        $add('mpesa.callback_base_url', 'https://your-public-domain.co.ke', 'string', 'Public base URL for Daraja callbacks');
        $add('mpesa.callback_ips', '196.201.214.200,196.201.214.206,196.201.213.114,196.201.214.207,196.201.214.208,196.201.213.44,196.201.212.127,196.201.212.138,196.201.212.129,196.201.212.136,196.201.212.74,196.201.212.69', 'string', 'Safaricom callback IP whitelist (comma separated)');
        $add('mpesa.paybill_display', '600000', 'string', 'Paybill number shown to members');
        $add('mpesa.b2c_approval_threshold', 100000, 'number', 'B2C payouts above this need approval (KES)');
        $add('mpesa.b2c_max_per_transaction', 250000, 'number', 'B2C maximum per transaction (KES)');
        $add('mpesa.b2c_max_per_member_day', 300000, 'number', 'B2C maximum per member per day (KES)');
        $add('mpesa.phone_change_cooloff_hours', 48, 'number', 'No payouts for N hours after a phone change (SIM swap)');
        $add('mpesa.float_alert_threshold', 200000, 'number', 'Alert when B2C float falls below (KES)');
        $add('mpesa.stk_query_after_minutes', 3, 'number', 'Query STK status if no callback after (minutes)');
        // Teller
        $add('teller.large_cash_threshold', 1000000, 'number', 'Large cash transaction threshold (AML, KES)');
        $add('teller.denominations', [1000, 500, 200, 100, 50, 40, 20, 10, 5, 1], 'json', 'Cash denominations');
        // Channels
        $add('channels.self_registration', true, 'boolean', 'Allow members to self-activate app/portal/USSD with OTP');
        $add('channels.max_pin_attempts', 3, 'number', 'Wrong PIN attempts before blocking');
        $add('channels.self_service_products', 'EMER', 'string', 'Extra loan product codes offered on digital channels (comma separated)');
        $add('channels.ussd_code', '*123#', 'string', 'USSD short code');
        // Dividends
        $add('dividends.computation_basis', 'weighted_monthly', 'string', 'Interest on deposits basis', 'weighted_monthly or closing_balance');
        $add('dividends.min_shares_for_eligibility', 0, 'number', 'Minimum share capital to qualify for dividend');
        $add('dividends.deduct_arrears', true, 'boolean', 'Recover loan arrears from dividends');
        $add('dividends.default_payout', 'fosa', 'string', 'Default payout option', 'fosa, capitalise, mpesa, bank');
        // Tax
        $add('tax.excise_rate', 20, 'number', 'Excise duty on fees (%)');
        $add('tax.wht_dividend_rate', 5, 'number', 'WHT on dividends (%)');
        $add('tax.wht_interest_rate', 15, 'number', 'WHT on interest (%)');
        // Notifications
        $add('notifications.sms_enabled', true, 'boolean', 'Send SMS (driver set in Integration Credentials; default writes to the log)');
        $add('notifications.sender_id', 'UKULIMA', 'string', 'SMS sender ID');
        // Collections
        $add('collections.arrears_tolerance', 100, 'number', 'Ignore arrears below (KES)');
        $add('collections.provision_net_of_deposits', false, 'boolean', 'Provision on balance net of borrower deposits');
        $add('collections.writeoff_min_class', 'loss', 'string', 'Minimum class for write-off');
        $add('collections.writeoff_min_days', 360, 'number', 'Minimum days in arrears for write-off');
        $add('collections.guarantor_notice_days', 30, 'number', 'Guarantor notice before recovery (days)');
        // Reports & bank
        $add('reports.min_core_to_assets', 10, 'number', 'SASRA: core capital / total assets minimum %');
        $add('reports.min_core_to_deposits', 8, 'number', 'SASRA: core capital / deposits minimum %');
        $add('reports.min_institutional_to_assets', 8, 'number', 'SASRA: institutional capital / assets minimum %');
        $add('reports.min_liquidity_ratio', 15, 'number', 'SASRA: liquidity ratio minimum %');
        $add('reports.max_par30', 5, 'number', 'Board PAR30 tolerance %');
        $add('bank.auto_allocate_member_deposits', true, 'boolean', 'Auto-allocate bank credits whose narration has a member/account reference');

        foreach ($S as [$key, $value, $type, $label, $desc]) {
            Models\Setting::updateOrCreate(['key' => $key], ['group' => explode('.', $key)[0], 'type' => $type, 'label' => $label, 'description' => $desc,
                'value' => is_array($value) ? json_encode($value) : (is_bool($value) ? ($value ? '1' : '0') : (string) $value)]);
        }
        app(\App\Services\SettingsService::class)->flush();

        // ------------------------------------------------ Approval workflows (spec 4.4)
        $role = Models\Role::pluck('id', 'code');
        $wf = [
            'loan_approval' => ['Loan approval', 48, [[0, 100000, 0, ['CREDIT_MANAGER']], [100000.01, 1000000, 0, ['CREDIT_MANAGER', 'CREDIT_COMMITTEE']], [1000000.01, null, 0, ['CREDIT_MANAGER', 'CREDIT_COMMITTEE', 'BOARD']], [0, null, 1, ['CREDIT_COMMITTEE', 'BOARD']]]],
            'journal' => ['Manual journal', 24, [[0, null, 0, ['CEO']]]],
            'reversal' => ['Transaction reversal', 24, [[0, null, 0, ['CEO']]]],
            'payment_voucher' => ['Payment voucher', 24, [[0, 50000, 0, ['FINANCE']], [50000.01, null, 0, ['CEO']]]],
            'member_registration' => ['Member registration', 24, [[0, null, 0, ['CEO']]]],
            'member_exit' => ['Member exit & refund', 72, [[0, null, 0, ['CEO']]]],
            'loan_writeoff' => ['Loan write-off', 168, [[0, null, 0, ['CEO', 'BOARD']]]],
            'teller_withdrawal' => ['Cash withdrawal above teller limit', 1, [[0, null, 0, ['SENIOR_TELLER']]]],
            'till_difference' => ['Till shortage/excess sign-off', 24, [[0, null, 0, ['SENIOR_TELLER']]]],
            'mpesa_b2c' => ['Large M-Pesa payout', 4, [[0, null, 0, ['CEO']]]],
            'dividend_final' => ['Dividend declaration', 168, [[0, null, 0, ['CEO', 'BOARD']]]],
            'role_permissions' => ['Role permission change', 24, [[0, null, 0, ['SYSADMIN']]]],
            'user_create' => ['New user activation', 24, [[0, null, 0, ['SYSADMIN']]]],
            'user_change' => ['User change', 24, [[0, null, 0, ['SYSADMIN']]]],
            'setup_change' => ['Setup change', 24, [[0, null, 0, ['SYSADMIN']]]],
            'settings_change' => ['Settings change', 24, [[0, null, 0, ['SYSADMIN']]]],
        ];
        foreach ($wf as $type => [$name, $sla, $bands]) {
            $w = Models\ApprovalWorkflow::updateOrCreate(['type' => $type], ['name' => $name, 'sla_hours' => $sla, 'is_active' => true]);
            $w->levels()->delete();
            foreach ($bands as [$min, $max, $insider, $roles]) {
                foreach ($roles as $i => $rc) {
                    $w->levels()->create(['min_amount' => $min, 'max_amount' => $max, 'insider_only' => (bool) $insider, 'level' => $i + 1, 'role_id' => $role[$rc]]);
                }
            }
        }
        foreach ([['TELLER', 'cash_withdrawal', 100000, 500000], ['SENIOR_TELLER', 'cash_withdrawal', 1000000, 5000000], ['FINANCE', 'journal', 500000, 0], ['CEO', 'journal', 0, 0]] as [$rc, $t, $per, $daily]) {
            Models\RoleLimit::updateOrCreate(['role_id' => $role[$rc], 'transaction_type' => $t], ['per_transaction_limit' => $per, 'daily_limit' => $daily]);
        }

        // ------------------------------------------------ Charges (spec 9.2 withdrawal tariff, 16)
        $tariff = [[0, 100, null, true], [101, 2500, 30], [2501, 5000, 50], [5001, 10000, 70], [10001, 20000, 100], [20001, 50000, 150], [50001, 100000, 200], [100001, 250000, 250], [250001, null, 300]];
        $tiers = array_map(fn ($t) => ['min' => $t[0], 'max' => $t[1], 'amount' => $t[2], 'percentage' => null, 'blocked' => $t[3] ?? false], $tariff);
        $charges = [
            ['WDL-CTR', 'Counter withdrawal fee', 'tiered', 0, 0, $tiers, 'withdrawal_counter', '4120'],
            ['WDL-MPESA', 'M-Pesa withdrawal fee', 'tiered', 0, 0, $tiers, 'withdrawal_mpesa', '4120'],
            ['WDL-BANK', 'Bank transfer (EFT) fee', 'fixed', 150, 0, null, 'withdrawal_bank', '4120'],
            ['LN-PROC', 'Loan processing fee', 'percentage', 0, 1, null, 'loan_disbursement', '4110'],
            ['LN-TOPUP', 'Loan top-up fee', 'percentage', 0, 0.5, null, 'topup', '4110'],
            ['LEDGER', 'Monthly ledger fee', 'fixed', 30, 0, null, 'monthly_ledger', '4140'],
            ['STMT', 'Statement fee', 'fixed', 100, 0, null, 'statement', '4140'],
            ['SHR-TRF', 'Share transfer fee', 'fixed', 500, 0, null, 'share_transfer', '4150'],
            ['CLOSE', 'Account closure fee', 'fixed', 200, 0, null, 'closure', '4160'],
        ];
        foreach ($charges as [$code, $name, $calc, $amt, $pct, $t, $event, $gl]) {
            Models\Charge::updateOrCreate(['code' => $code], ['name' => $name, 'calculation' => $calc, 'amount' => $amt, 'percentage' => $pct, 'tiers' => $t, 'trigger' => $event === 'monthly_ledger' ? 'periodic' : 'event',
                'event' => $event, 'excise_applicable' => true, 'income_gl_id' => $this->gl($gl), 'min_amount' => $code === 'LN-PROC' ? 500 : null, 'max_amount' => $code === 'LN-PROC' ? 20000 : null,
                'waiver_limit' => 5000, 'is_active' => true]);
        }

        // ------------------------------------------------ Membership & products
        foreach ([['CHK', 'Check-off (employed)', 'checkoff', 2000], ['DIR', 'Direct / self-employed', 'direct', 1500], ['DIA', 'Diaspora', 'diaspora', 3000], ['STF', 'Staff', 'staff', 2000]] as [$c, $n, $t, $min]) {
            Models\MemberCategory::updateOrCreate(['code' => $c], ['name' => $n, 'type' => $t, 'min_monthly_deposit' => $min, 'min_shares' => 0, 'is_active' => true]);
        }
        $share = Models\ShareProduct::updateOrCreate(['code' => 'SHR'], ['name' => 'Ordinary Share Capital', 'par_value' => 100, 'min_shares' => 200, 'max_holding_percent' => 20, 'min_monthly_purchase' => 500,
            'completion_months' => 24, 'allow_installments' => true, 'required_for_loan' => false, 'transfer_fee' => 500, 'dividend_basis' => 'weighted_monthly', 'gl_account_id' => $this->gl('3010'),
            'fee_income_gl_id' => $this->gl('4150'), 'is_default' => true, 'is_active' => true]);
        $deposit = Models\DepositProduct::updateOrCreate(['code' => 'DEP'], ['name' => 'Member Deposits (BOSA)', 'min_monthly_contribution' => 1000, 'contribution_change_rule' => 'any_time', 'track_arrears' => true,
            'arrears_penalty' => 0, 'loan_multiplier' => 3, 'min_deposit_age_months' => 6, 'interest_method' => 'weighted_monthly', 'allow_lump_sum' => true, 'lump_sum_qualify_months' => 3,
            'gl_account_id' => $this->gl('2010'), 'interest_expense_gl_id' => $this->gl('5010'), 'interest_payable_gl_id' => $this->gl('2210'), 'is_default' => true, 'is_active' => true]);
        $limits = ['counter' => ['per_txn' => 1000000, 'daily' => 2000000], 'mpesa' => ['per_txn' => 150000, 'daily' => 300000], 'app' => ['per_txn' => 150000, 'daily' => 300000], 'transfer' => ['per_txn' => 1000000, 'daily' => 2000000]];
        Models\SavingsProduct::updateOrCreate(['code' => 'ORD'], ['name' => 'Ordinary Savings (FOSA)', 'eligible_member_types' => ['individual', 'group', 'corporate'], 'opening_balance' => 0, 'min_balance' => 500,
            'interest_tiers' => [['min' => 0, 'max' => 99999.99, 'rate' => 0], ['min' => 100000, 'max' => null, 'rate' => 2]], 'interest_method' => 'daily_balance', 'interest_posting' => 'annually',
            'withdrawal_limits' => $limits, 'withdrawals_locked' => false, 'free_withdrawals' => 0, 'notice_days' => 0, 'dormancy_months' => 12, 'allow_overdraft' => false, 'self_open' => true,
            'withdrawal_charge_counter' => 'WDL-CTR', 'withdrawal_charge_mpesa' => 'WDL-MPESA', 'withdrawal_charge_bank' => 'WDL-BANK', 'ledger_fee_charge' => null, 'closure_charge' => 'CLOSE',
            'gl_account_id' => $this->gl('2050'), 'interest_expense_gl_id' => $this->gl('5020'), 'interest_payable_gl_id' => $this->gl('2220'), 'is_default' => true, 'is_active' => true]);
        Models\SavingsProduct::updateOrCreate(['code' => 'HOL'], ['name' => 'Holiday / Target Saver', 'eligible_member_types' => ['individual'], 'opening_balance' => 0, 'min_balance' => 0,
            'interest_tiers' => [['min' => 0, 'max' => null, 'rate' => 6]], 'interest_method' => 'daily_balance', 'interest_posting' => 'annually', 'withdrawal_limits' => $limits,
            'withdrawals_locked' => true, 'free_withdrawals' => 0, 'notice_days' => 0, 'dormancy_months' => 24, 'allow_overdraft' => false, 'self_open' => true,
            'gl_account_id' => $this->gl('2051'), 'interest_expense_gl_id' => $this->gl('5020'), 'interest_payable_gl_id' => $this->gl('2220'), 'is_default' => false, 'is_active' => true]);
        Models\FdProduct::updateOrCreate(['code' => 'FD'], ['name' => 'Fixed Deposit', 'terms' => [3, 6, 12], 'min_amount' => 50000,
            'rate_matrix' => [['term' => 3, 'min' => 50000, 'max' => 999999.99, 'rate' => 8], ['term' => 3, 'min' => 1000000, 'max' => null, 'rate' => 9], ['term' => 6, 'min' => 50000, 'max' => 999999.99, 'rate' => 9.5],
                ['term' => 6, 'min' => 1000000, 'max' => null, 'rate' => 10.5], ['term' => 12, 'min' => 50000, 'max' => 999999.99, 'rate' => 11], ['term' => 12, 'min' => 1000000, 'max' => null, 'rate' => 12]],
            'interest_payment' => 'maturity', 'default_maturity_instruction' => 'pay_fosa', 'allow_premature' => true, 'premature_penalty' => 'savings_rate', 'premature_rate' => 2, 'wht_rate' => 15,
            'max_lien_percent' => 90, 'non_members_allowed' => false, 'gl_account_id' => $this->gl('2060'), 'interest_expense_gl_id' => $this->gl('5030'), 'interest_payable_gl_id' => $this->gl('2230'),
            'wht_payable_gl_id' => $this->gl('2410'), 'is_active' => true]);

        $loanGl = fn ($principal) => ['principal_gl_id' => $this->gl($principal), 'interest_receivable_gl_id' => $this->gl('1290'), 'interest_income_gl_id' => $this->gl('4010'),
            'penalty_income_gl_id' => $this->gl('4050'), 'fee_income_gl_id' => $this->gl('4110'), 'insurance_payable_gl_id' => $this->gl('2310'), 'provision_gl_id' => $this->gl('1410')];
        $common = ['rate_basis' => 'monthly', 'interest_timing' => 'monthly', 'repayment_frequency' => 'monthly', 'due_day' => null, 'repayment_channels' => ['checkoff', 'mpesa', 'standing_order', 'cash'],
            'allocation_order' => ['penalty', 'insurance', 'interest', 'principal'], 'overpayment_handling' => 'prepay', 'require_full_shares' => false, 'block_if_arrears' => true,
            'crb_check' => false, 'affordability_ratio' => 0.3333, 'self_guarantee' => true, 'allow_fd_lien' => true, 'charges_mode' => 'upfront', 'penalty_grace_days' => 5,
            'disbursement_channels' => ['fosa', 'mpesa', 'bank'], 'approval_workflow' => 'loan_approval', 'is_active' => true];
        $products = [
            'DEV' => ['Development Loan', 'bosa', 'normal', 10000, 3000000, 3, 1, 48, 1.0, 'reducing', 6, 2, 1, 2, 3, 1, 0.25, 2, 'LN-PROC', 'LN-TOPUP', true, 50, '1210'],
            'EMER' => ['Emergency Loan', 'bosa', 'normal', 5000, 200000, 1, 1, 12, 1.2, 'reducing', 3, 1, 0, 0, 3, 2, 0, 2, 'LN-PROC', null, false, 0, '1220'],
            'SCH' => ['School Fees Loan', 'bosa', 'normal', 5000, 300000, 1, 1, 12, 1.0, 'reducing', 3, 1, 1, 1, 3, 2, 0, 2, 'LN-PROC', null, false, 0, '1230'],
            'INST' => ['M-Pesa Instant Loan', 'fosa', 'instant_mobile', 500, 50000, 1, 1, 1, 10, 'flat', 3, 1, 0, 0, 2, 1, 0, 5, null, null, false, 0, '1240'],
        ];
        foreach ($products as $code => [$name, $seg, $kind, $min, $max, $mult, $minP, $maxP, $rate, $method, $memberMonths, $running, $reqG, $minG, $maxRunning, $topup, $ins, $pen, $charge, $topupCharge, $allowTopup, $topupPct, $gl]) {
            Models\LoanProduct::updateOrCreate(['code' => $code], array_merge($common, $loanGl($gl), [
                'name' => $name, 'segment' => strtoupper($seg), 'product_kind' => $kind, 'min_amount' => $min, 'max_amount' => $max, 'deposit_multiplier' => $mult, 'single_obligor_percent' => 25,
                'min_period' => $minP, 'max_period' => $maxP, 'grace_period' => 0, 'interest_rate' => $rate, 'interest_method' => $method, 'min_membership_months' => $memberMonths,
                'min_deposit_age_months' => 0, 'max_running_loans' => $maxRunning, 'max_age_years' => 70, 'requires_guarantors' => (bool) $reqG, 'min_guarantors' => $minG, 'max_guarantors' => 10,
                'collateral_types' => ['title_deed', 'logbook', 'fixed_deposit'], 'charge_codes' => $charge ? [$charge] : [], 'insurance_rate' => $ins, 'penalty_rate' => $pen, 'penalty_cap' => null,
                'allow_topup' => $allowTopup, 'topup_min_repaid_percent' => $topupPct, 'topup_charge_code' => $topupCharge, 'min_score' => $kind === 'instant_mobile' ? 40 : null,
                'score_limit_percent' => $kind === 'instant_mobile' ? 50 : null, 'disbursement_channels' => $kind === 'instant_mobile' ? ['mpesa'] : ['fosa', 'mpesa', 'bank'],
            ]));
        }
        Models\GuarantorSetting::query()->delete();
        Models\GuarantorSetting::create(['max_exposure_rule' => 'free_deposits', 'exposure_multiple' => 1, 'min_guarantee' => 1000, 'max_guarantees' => 10,
            'acceptance_channels' => ['app', 'ussd', 'branch'], 'release_rule' => 'proportional', 'allow_substitution' => true]);
        foreach ([['performing', 'Performing', 0, 0, 1, false, 'None'], ['watch', 'Watch', 1, 30, 5, false, 'SMS reminder; call'], ['substandard', 'Substandard', 31, 180, 25, true, 'Demand notice; notify guarantors'],
            ['doubtful', 'Doubtful', 181, 360, 50, true, 'Guarantor recovery; legal notice'], ['loss', 'Loss', 361, null, 100, true, 'Write-off proposal to Board']] as $i => [$c, $n, $min, $max, $pct, $susp, $action]) {
            Models\ProvisioningClass::updateOrCreate(['code' => $c], ['name' => $n, 'min_days' => $min, 'max_days' => $max, 'provision_percent' => $pct, 'action' => $action,
                'notify_member' => $min > 0, 'notify_guarantors' => $min > 30, 'suspend_interest' => $susp, 'sort' => $i + 1, 'effective_date' => $today->copy()->startOfYear()]);
        }

        // ------------------------------------------------ Check-off employers
        Models\Employer::updateOrCreate(['code' => 'TSC'], ['name' => 'Teachers Service Commission', 'contact_person' => 'Payroll Manager', 'email' => 'payroll@tsc.go.ke', 'phone' => '0200000000',
            'payroll_cutoff_day' => 15, 'remittance_due_day' => 10, 'late_remittance_days' => 5, 'clearing_gl_id' => $this->gl('1510'), 'schedule_format' => 'csv',
            'deduction_codes' => ['101' => 'DEP', '102' => 'SHR', '103' => 'LN'], 'variance_handling' => 'suspense', 'is_active' => true]);
        Models\Employer::updateOrCreate(['code' => 'CTY'], ['name' => 'County Government of Nakuru', 'contact_person' => 'HR Officer', 'payroll_cutoff_day' => 18, 'remittance_due_day' => 10,
            'late_remittance_days' => 5, 'clearing_gl_id' => $this->gl('1510'), 'schedule_format' => 'csv', 'deduction_codes' => ['D01' => 'DEP', 'D02' => 'SHR', 'D03' => 'LN'], 'variance_handling' => 'suspense', 'is_active' => true]);

        // ------------------------------------------------ M-Pesa, bank, teller
        Models\MpesaShortcode::updateOrCreate(['shortcode' => '600000'], ['name' => 'Collections Paybill', 'type' => 'paybill', 'environment' => 'sandbox', 'validation_enabled' => true,
            'validation_timeout_action' => 'Completed', 'reject_unresolved' => false, 'min_amount' => 10, 'max_amount' => 250000, 'collection_gl_id' => $this->gl('1110'),
            'charges_gl_id' => $this->gl('5310'), 'suspense_gl_id' => $this->gl('2510'), 'branch_id' => $hq->id, 'is_active' => true,
            'secrets' => ['consumer_key' => '', 'consumer_secret' => '', 'passkey' => '']]);
        Models\MpesaShortcode::updateOrCreate(['shortcode' => '600001'], ['name' => 'Payouts B2C', 'type' => 'b2c', 'environment' => 'sandbox', 'validation_enabled' => false, 'reject_unresolved' => false,
            'min_amount' => 10, 'max_amount' => 250000, 'collection_gl_id' => $this->gl('1120'), 'charges_gl_id' => $this->gl('5310'), 'branch_id' => $hq->id, 'is_active' => true, 'last_balance' => 0,
            'secrets' => ['consumer_key' => '', 'consumer_secret' => '', 'initiator_name' => '', 'initiator_password' => '']]);
        foreach ([['DEP', 'deposit', 'Member deposits'], ['SHR', 'share', 'Share capital'], ['SAV', 'savings', 'FOSA savings'], ['LN', 'loan', 'Loan repayment (oldest in arrears first)'], ['REG', 'registration', 'Registration fee']] as [$c, $t, $d]) {
            Models\MpesaReferenceCode::updateOrCreate(['code' => $c], ['target_type' => $t, 'description' => $d, 'accept_mpesa' => true, 'is_active' => true]);
        }
        $holProduct = Models\SavingsProduct::where('code', 'HOL')->value('id');
        Models\MpesaReferenceCode::updateOrCreate(['code' => 'HOL'], ['target_type' => 'savings', 'product_id' => $holProduct, 'description' => 'Holiday saver', 'accept_mpesa' => true, 'is_active' => true]);
        Models\BankAccount::updateOrCreate(['account_no' => '01100000001'], ['bank_name' => 'Co-operative Bank', 'branch_name' => 'Nairobi Business Centre', 'account_name' => 'Ukulima Bora Sacco', 'currency' => 'KES',
            'purpose' => 'operations', 'gl_account_id' => $this->gl('1101'), 'charges_gl_id' => $this->gl('5320'), 'statement_format' => 'csv',
            'column_mapping' => ['date' => 'date', 'reference' => 'reference', 'narration' => 'narration', 'debit' => 'debit', 'credit' => 'credit', 'balance' => 'balance'], 'match_date_window' => 3, 'match_tolerance' => 0, 'is_active' => true]);
        $vault = Models\Vault::updateOrCreate(['branch_id' => $hq->id], ['name' => 'HQ Main Vault', 'gl_account_id' => $this->gl('1010'), 'custodians' => [], 'balance' => 0]);
        $teller = Models\User::where('username', 'teller')->value('id');
        $sup = Models\User::where('username', 'supervisor')->value('id');
        Models\Till::updateOrCreate(['code' => 'T01'], ['branch_id' => $hq->id, 'user_id' => $teller, 'gl_account_id' => $this->gl('1020'), 'max_cash' => 2000000, 'balance' => 0, 'status' => 'closed']);
        Models\Till::updateOrCreate(['code' => 'T02'], ['branch_id' => $hq->id, 'user_id' => $sup, 'gl_account_id' => $this->gl('1020'), 'max_cash' => 5000000, 'balance' => 0, 'status' => 'closed']);
        $vault->update(['custodians' => array_values(array_filter([$sup, Models\User::where('username', 'ceo')->value('id')]))]);

        Models\IntegrationCredential::updateOrCreate(['service' => 'sms', 'name' => 'SMS gateway'], ['environment' => 'sandbox', 'config' => ['driver' => 'log', 'sender_id' => 'UKULIMA'],
            'secrets' => ['username' => '', 'api_key' => ''], 'is_active' => true, 'status' => 'unknown']);

        // ------------------------------------------------ Fixed asset categories
        foreach ([['Land', 'straight_line', 0, 0, '1710', null, true], ['Buildings', 'straight_line', 2.5, 40, '1720', '1761', false], ['Motor Vehicles', 'reducing_balance', 25, 4, '1730', '1763', false],
            ['Furniture & Fittings', 'straight_line', 12.5, 8, '1740', '1764', false], ['Computers & ICT', 'straight_line', 33.33, 3, '1750', '1765', false]] as [$n, $method, $rate, $life, $cost, $acc, $land]) {
            Models\AssetCategory::updateOrCreate(['name' => $n], ['depreciation_method' => $method, 'rate' => $rate, 'useful_life_years' => $life, 'capitalisation_threshold' => 10000, 'is_land' => $land,
                'cost_gl_id' => $this->gl($cost), 'accum_depreciation_gl_id' => $acc ? $this->gl($acc) : $this->gl($cost), 'depreciation_expense_gl_id' => $this->gl('5410'), 'disposal_gl_id' => $this->gl('4900')]);
        }

        // ------------------------------------------------ SMS templates (Module 17)
        $sms = [
            'deposit_received' => 'Dear {Name}, KES {Amount} received via {Channel} Ref {Ref} to {Account}. Bal: {Balance}. {Sacco}',
            'withdrawal' => 'Dear {Name}, KES {Amount} withdrawn from {Account} via {Channel}. Charges KES {Charge}. Bal: {Balance}. {Sacco}',
            'welcome' => 'Welcome to {Sacco}, {Name}! Your member number is {MemberNo}. Pay via Paybill {Paybill} Account {MemberNo}.',
            'loan_applied' => 'Dear {Name}, your {Product} application {LoanNo} of KES {Amount} has been received. {Sacco}',
            'guarantor_request' => 'Dear {Name}, {Borrower} has requested you to guarantee KES {Amount} for loan {LoanNo}. Respond on the app, portal or USSD. {Sacco}',
            'guarantor_accepted' => 'Dear {Name}, {Guarantor} accepted to guarantee KES {Amount} on loan {LoanNo}. {Sacco}',
            'guarantor_declined' => 'Dear {Name}, {Guarantor} declined to guarantee loan {LoanNo}. Please nominate another guarantor. {Sacco}',
            'loan_approved' => 'Dear {Name}, loan {LoanNo} of KES {Amount} has been approved. {Sacco}',
            'loan_rejected' => 'Dear {Name}, loan {LoanNo} was not approved: {Reason}. {Sacco}',
            'loan_disbursed' => 'Dear {Name}, loan {LoanNo} KES {Amount} disbursed. Net KES {Net} sent to {Channel}. Instalment KES {Installment}. {Sacco}',
            'loan_cleared' => 'Congratulations {Name}! Loan {LoanNo} is fully repaid. Your guarantors have been released. {Sacco}',
            'repayment_due' => 'Dear {Name}, loan {LoanNo} instalment of KES {Amount} is due on {DueDate}. Pay via Paybill {Paybill} Account {MemberNo}#LN. {Sacco}',
            'arrears_reminder' => 'Dear {Name}, loan {LoanNo} is {Days} days in arrears (KES {Amount}). Pay via Paybill {Paybill} Account {MemberNo}#LN to avoid penalties. {Sacco}',
            'guarantor_arrears' => 'Dear {Name}, loan {LoanNo} for {Borrower} which you guaranteed is {Days} days in arrears (KES {Amount}). {Sacco}',
            'guarantor_recovery' => 'Dear {Name}, KES {Amount} has been recovered from your deposits for loan {LoanNo} ({Borrower}) which you guaranteed. {Sacco}',
            'stk_failed' => 'Dear {Name}, your M-Pesa payment of KES {Amount} was not completed: {Reason}. {Sacco}',
            'b2c_failed' => 'Dear {Name}, your M-Pesa payout of KES {Amount} could not be sent. The amount remains in your account. {Sacco}',
            'member_exit' => 'Dear {Name}, your membership exit has been processed. Net refund KES {Amount}. {Sacco}',
            'fd_booked' => 'Dear {Name}, fixed deposit {FdNo} of KES {Amount} at {Rate}% matures on {MaturityDate}. {Sacco}',
            'fd_matured' => 'Dear {Name}, fixed deposit {FdNo} has matured. Interest KES {Amount} (net of WHT). {Sacco}',
            'dividend_paid' => 'Dear {Name}, your {Year} dividend and interest of KES {Amount} (net KES {Net}) has been paid to {Channel}. {Sacco}',
            'checkoff_shortfall' => 'Dear {Name}, your check-off deduction was short by KES {Amount}. Please pay via Paybill {Paybill} Account {MemberNo}. {Sacco}',
        ];
        foreach ($sms as $event => $body) {
            Models\SmsTemplate::updateOrCreate(['event' => $event, 'language' => 'en', 'channel' => 'sms'], ['body' => $body, 'is_transactional' => true, 'is_active' => true]);
        }
        Models\TransactionType::updateOrCreate(['code' => 'DEP-MPESA'], ['name' => 'M-Pesa deposit', 'statement_description' => 'M-Pesa deposit', 'module' => 'mpesa', 'is_active' => true]);
        Models\TransactionType::updateOrCreate(['code' => 'WDL-CASH'], ['name' => 'Cash withdrawal', 'statement_description' => 'Cash withdrawal', 'module' => 'teller', 'is_active' => true]);
        Models\TransactionType::updateOrCreate(['code' => 'LN-DISB'], ['name' => 'Loan disbursement', 'statement_description' => 'Loan disbursement', 'module' => 'loans', 'is_active' => true]);
        Models\TransactionType::updateOrCreate(['code' => 'LN-REPAY'], ['name' => 'Loan repayment', 'statement_description' => 'Loan repayment', 'module' => 'loans', 'is_active' => true]);
    }
}
