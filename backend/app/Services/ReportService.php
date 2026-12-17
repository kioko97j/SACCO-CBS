<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\GlAccount;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MpesaTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Module 19: Reports, dashboards and regulatory returns. Every report returns {title, columns, rows, totals}. */
class ReportService
{
    /** Catalogue: key => [title, group, permission, params] */
    public function catalogue(): array
    {
        $d = ['date' => 'date'];
        $r = ['from' => 'date', 'to' => 'date'];

        return [
            'trial_balance' => ['Trial Balance', 'Financial', 'reports.reports', $d],
            'balance_sheet' => ['Statement of Financial Position', 'Financial', 'reports.reports', $d],
            'income_statement' => ['Statement of Comprehensive Income', 'Financial', 'reports.reports', $r],
            'gl_detail' => ['General Ledger Detail', 'Financial', 'reports.reports', $r + ['gl_account_id' => 'gl']],
            'control_reconciliation' => ['Control Account vs Sub-ledger', 'Financial', 'reports.reports', []],
            'budget_vs_actual' => ['Budget vs Actual', 'Financial', 'reports.reports', ['year' => 'number']],
            'capital_adequacy' => ['SASRA Capital Adequacy Return', 'Regulatory (SASRA)', 'reports.regulatory_returns', $d],
            'liquidity' => ['SASRA Liquidity Statement (DT)', 'Regulatory (SASRA)', 'reports.regulatory_returns', $d],
            'risk_classification' => ['SASRA Risk Classification & Provisioning', 'Regulatory (SASRA)', 'reports.regulatory_returns', []],
            'deposits_return' => ['SASRA Deposits Return (by size band)', 'Regulatory (SASRA)', 'reports.regulatory_returns', []],
            'insider_loans' => ['Insider Lending & Large Exposures', 'Regulatory (SASRA)', 'reports.regulatory_returns', []],
            'tax_schedule' => ['KRA Excise Duty & WHT Schedule', 'Regulatory (SASRA)', 'reports.regulatory_returns', $r],
            'membership_register' => ['Membership Register', 'Membership', 'reports.reports', ['status' => 'text']],
            'kyc_incomplete' => ['KYC Incomplete / AML High-risk', 'Membership', 'reports.reports', []],
            'share_register' => ['Share Register', 'Shares & Deposits', 'reports.reports', []],
            'deposit_register' => ['Deposit Register (free vs pledged)', 'Shares & Deposits', 'reports.reports', []],
            'contribution_defaulters' => ['Contribution Defaulters', 'Shares & Deposits', 'reports.reports', ['month' => 'month']],
            'savings_balances' => ['FOSA Savings Balances', 'Savings', 'reports.reports', []],
            'fd_register' => ['Fixed Deposit Register & Maturity Profile', 'Savings', 'reports.reports', []],
            'loan_portfolio' => ['Loan Portfolio', 'Loans', 'reports.reports', []],
            'par' => ['Portfolio at Risk & Loan Ageing', 'Loans', 'reports.reports', []],
            'loan_pipeline' => ['Loan Applications Pipeline', 'Loans', 'reports.reports', $r],
            'disbursements' => ['Disbursements', 'Loans', 'reports.reports', $r],
            'repayments_due' => ['Repayments Due', 'Loans', 'reports.reports', $r],
            'guarantor_register' => ['Guarantor Register', 'Loans', 'reports.reports', []],
            'top_borrowers' => ['Top 20 Borrowers', 'Loans', 'reports.reports', []],
            'mpesa_receipts' => ['M-Pesa Receipts', 'Channels', 'reports.reports', $r],
            'suspense_ageing' => ['M-Pesa Suspense Ageing', 'Channels', 'reports.reports', []],
            'b2c_payouts' => ['M-Pesa B2C Payouts', 'Channels', 'reports.reports', $r],
            'teller_journal' => ['Teller Transaction Journal', 'Channels', 'reports.reports', $d],
            'fee_income' => ['Fee Income by Charge', 'Income', 'reports.reports', $r],
            'fixed_assets' => ['Fixed Asset Register', 'Assets', 'reports.reports', []],
            'audit_trail' => ['Audit Trail', 'Administration', 'admin.audit', $r],
            'user_access' => ['User Access Listing', 'Administration', 'admin.audit', []],
            'sms_log' => ['Messages Sent', 'Administration', 'reports.reports', $r],
        ];
    }

    public function run(string $key, array $p): array
    {
        $cat = $this->catalogue()[$key] ?? throw new BusinessException('Unknown report.');
        $method = lcfirst(str_replace('_', '', ucwords($key, '_')));
        $p['date'] = $p['date'] ?? business_date()->toDateString();
        $p['from'] = $p['from'] ?? business_date()->copy()->startOfMonth()->toDateString();
        $p['to'] = $p['to'] ?? business_date()->toDateString();
        $res = $this->{$method}($p);

        return array_merge(['title' => $cat[0], 'key' => $key, 'params' => $p, 'generated_at' => now()->toDateTimeString(), 'sacco' => setting('institution.name')], $res);
    }

    protected function cols(array $c): array
    {
        return collect($c)->map(fn ($v, $k) => is_array($v) ? ['key' => $k, 'label' => $v[0], 'type' => $v[1]] : ['key' => $k, 'label' => $v, 'type' => 'text'])->values()->all();
    }

    /** GL balances (debit - credit) per account up to $to (and from $from). */
    public function glBalances(?string $to, ?string $from = null)
    {
        return DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->where('journals.status', '!=', 'pending')
            ->when($to, fn ($q) => $q->where('journals.transaction_date', '<=', $to))
            ->when($from, fn ($q) => $q->where('journals.transaction_date', '>=', $from))
            ->groupBy('journal_lines.gl_account_id')
            ->select('journal_lines.gl_account_id', DB::raw('SUM(journal_lines.debit) d'), DB::raw('SUM(journal_lines.credit) c'))
            ->get()->keyBy('gl_account_id');
    }

    protected function trialBalance(array $p): array
    {
        $b = $this->glBalances($p['date']);
        $rows = [];
        foreach (GlAccount::where('is_header', false)->orderBy('code')->get() as $g) {
            $net = (float) ($b[$g->id]->d ?? 0) - (float) ($b[$g->id]->c ?? 0);
            if (abs($net) < 0.005) {
                continue;
            }
            $rows[] = ['code' => $g->code, 'name' => $g->name, 'type' => $g->type, 'debit' => $net > 0 ? money($net) : 0, 'credit' => $net < 0 ? money(-$net) : 0];
        }

        return ['columns' => $this->cols(['code' => 'Code', 'name' => 'Account', 'type' => 'Type', 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money']]),
            'rows' => $rows, 'totals' => ['debit' => money(array_sum(array_column($rows, 'debit'))), 'credit' => money(array_sum(array_column($rows, 'credit')))]];
    }

    /** Totals by GL type, sign-adjusted so all are positive in their normal direction. */
    public function typeTotals(?string $to, ?string $from = null): array
    {
        $b = $this->glBalances($to, $from);
        $t = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'income' => 0, 'expense' => 0];
        $by = [];
        foreach (GlAccount::where('is_header', false)->get() as $g) {
            $net = (float) ($b[$g->id]->d ?? 0) - (float) ($b[$g->id]->c ?? 0);
            $v = in_array($g->type, ['asset', 'expense']) ? $net : -$net;
            $t[$g->type] += $v;
            $by[$g->id] = ['gl' => $g, 'amount' => $v];
        }

        return [$t, $by];
    }

    protected function balanceSheet(array $p): array
    {
        [$t, $by] = $this->typeTotals($p['date']);
        $rows = [];
        foreach (['asset' => 'ASSETS', 'liability' => 'LIABILITIES', 'equity' => 'EQUITY'] as $type => $label) {
            $rows[] = ['line' => $label, 'amount' => null, 'bold' => true];
            foreach (collect($by)->filter(fn ($x) => $x['gl']->type === $type && abs($x['amount']) >= 0.005)->sortBy(fn ($x) => $x['gl']->code) as $x) {
                $rows[] = ['line' => '    '.$x['gl']->code.' '.$x['gl']->name, 'amount' => money($x['amount'])];
            }
            if ($type === 'equity') {
                $rows[] = ['line' => '    Current period surplus', 'amount' => money($t['income'] - $t['expense'])];
            }
            $total = $type === 'equity' ? $t['equity'] + $t['income'] - $t['expense'] : $t[$type];
            $rows[] = ['line' => 'Total '.strtolower($label), 'amount' => money($total), 'bold' => true];
        }
        $rows[] = ['line' => 'Total liabilities and equity', 'amount' => money($t['liability'] + $t['equity'] + $t['income'] - $t['expense']), 'bold' => true];

        return ['columns' => $this->cols(['line' => 'Line', 'amount' => ['KES', 'money']]), 'rows' => $rows];
    }

    protected function incomeStatement(array $p): array
    {
        [$t, $by] = $this->typeTotals($p['to'], $p['from']);
        $rows = [];
        foreach (['income' => 'INCOME', 'expense' => 'EXPENSES'] as $type => $label) {
            $rows[] = ['line' => $label, 'amount' => null, 'bold' => true];
            foreach (collect($by)->filter(fn ($x) => $x['gl']->type === $type && abs($x['amount']) >= 0.005)->sortBy(fn ($x) => $x['gl']->code) as $x) {
                $rows[] = ['line' => '    '.$x['gl']->code.' '.$x['gl']->name, 'amount' => money($x['amount'])];
            }
            $rows[] = ['line' => 'Total '.strtolower($label), 'amount' => money($t[$type]), 'bold' => true];
        }
        $rows[] = ['line' => 'SURPLUS / (DEFICIT)', 'amount' => money($t['income'] - $t['expense']), 'bold' => true];

        return ['columns' => $this->cols(['line' => 'Line', 'amount' => ['KES', 'money']]), 'rows' => $rows];
    }

    protected function glDetail(array $p): array
    {
        $gl = GlAccount::findOrFail($p['gl_account_id'] ?? 0);
        $opening = PostingService::glBalance($gl->id, Carbon::parse($p['from'])->subDay()->toDateString());
        $lines = DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('gl_account_id', $gl->id)
            ->whereBetween('journals.transaction_date', [$p['from'], $p['to']])->where('journals.status', '!=', 'pending')->orderBy('journals.transaction_date')->orderBy('journals.id')
            ->get(['journals.transaction_date', 'journals.journal_no', 'journals.reference', DB::raw('COALESCE(journal_lines.narration, journals.narration) narration'), 'journal_lines.debit', 'journal_lines.credit']);
        $bal = $opening;
        $rows = [['transaction_date' => $p['from'], 'journal_no' => '', 'reference' => '', 'narration' => 'Opening balance', 'debit' => null, 'credit' => null, 'balance' => $opening]];
        foreach ($lines as $l) {
            $bal += $l->debit - $l->credit;
            $rows[] = (array) $l + ['balance' => money($bal)];
        }

        return ['subtitle' => "{$gl->code} {$gl->name}", 'columns' => $this->cols(['transaction_date' => ['Date', 'date'], 'journal_no' => 'Journal', 'reference' => 'Ref', 'narration' => 'Narration', 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money'], 'balance' => ['Balance', 'money']]),
            'rows' => $rows, 'totals' => ['debit' => money($lines->sum('debit')), 'credit' => money($lines->sum('credit'))]];
    }

    protected function controlReconciliation(array $p): array
    {
        $rows = [];
        foreach (['share' => \App\Models\ShareProduct::class, 'deposit' => \App\Models\DepositProduct::class, 'savings' => \App\Models\SavingsProduct::class] as $type => $cls) {
            foreach ($cls::all() as $prod) {
                $sub = (float) Account::where('product_type', $type)->where('product_id', $prod->id)->sum('balance');
                $gl = -PostingService::glBalance($prod->gl_account_id);
                $rows[] = ['control' => $prod->name, 'gl' => GlAccount::find($prod->gl_account_id)?->code, 'sub_ledger' => money($sub), 'gl_balance' => money($gl), 'difference' => money($gl - $sub)];
            }
        }
        foreach (\App\Models\LoanProduct::all() as $lp) {
            $sub = (float) Loan::where('loan_product_id', $lp->id)->sum('principal_balance');
            $gl = PostingService::glBalance($lp->principal_gl_id);
            $rows[] = ['control' => $lp->name.' (principal)', 'gl' => GlAccount::find($lp->principal_gl_id)?->code, 'sub_ledger' => money($sub), 'gl_balance' => money($gl), 'difference' => money($gl - $sub)];
        }

        return ['columns' => $this->cols(['control' => 'Control', 'gl' => 'GL', 'sub_ledger' => ['Sub-ledger', 'money'], 'gl_balance' => ['GL balance', 'money'], 'difference' => ['Difference', 'money']]), 'rows' => $rows];
    }

    protected function budgetVsActual(array $p): array
    {
        $year = (int) ($p['year'] ?? business_date()->year);
        [, $by] = $this->typeTotals("{$year}-12-31", "{$year}-01-01");
        $rows = \App\Models\Budget::where('year', $year)->with('glAccount')->get()->map(function ($b) use ($by) {
            $actual = $by[$b->gl_account_id]['amount'] ?? 0;

            return ['gl' => $b->glAccount->code.' '.$b->glAccount->name, 'budget' => (float) $b->annual_amount, 'actual' => money($actual), 'variance' => money($actual - $b->annual_amount),
                'pct' => $b->annual_amount > 0 ? round($actual / $b->annual_amount * 100, 1) : null];
        })->all();

        return ['columns' => $this->cols(['gl' => 'GL account', 'budget' => ['Budget', 'money'], 'actual' => ['Actual', 'money'], 'variance' => ['Variance', 'money'], 'pct' => ['% used', 'number']]), 'rows' => $rows];
    }

    // ---------------------------------------------------------------- SASRA

    public function prudentialRatios(?string $date = null): array
    {
        $date ??= business_date()->toDateString();
        [$t, $by] = $this->typeTotals($date);
        $sum = fn ($filter) => collect($by)->filter($filter)->sum('amount');
        $core = $sum(fn ($x) => $x['gl']->is_core_capital) + ($t['income'] - $t['expense']) * 0; // current surplus excluded until appropriated
        $institutional = $sum(fn ($x) => $x['gl']->type === 'equity' && $x['gl']->is_core_capital && ! str_contains(strtolower($x['gl']->name), 'share capital'));
        $deposits = $sum(fn ($x) => $x['gl']->category === 'deposits');
        $savings = $sum(fn ($x) => $x['gl']->category === 'deposits' && ! str_contains(strtolower($x['gl']->name), 'non-withdrawable'));
        $shortTerm = $sum(fn ($x) => $x['gl']->type === 'liability' && $x['gl']->category === 'other_liabilities');
        $liquid = $sum(fn ($x) => $x['gl']->is_liquid_asset);
        $loans = $sum(fn ($x) => $x['gl']->category === 'loans');
        $assets = $t['asset'];

        return [
            'total_assets' => money($assets), 'core_capital' => money($core), 'institutional_capital' => money($institutional), 'total_deposits' => money($deposits),
            'liquid_assets' => money($liquid), 'savings_and_short_term' => money($savings + $shortTerm), 'loans' => money($loans),
            'core_to_assets' => $assets > 0 ? round($core / $assets * 100, 2) : 0,
            'core_to_deposits' => $deposits > 0 ? round($core / $deposits * 100, 2) : 0,
            'institutional_to_assets' => $assets > 0 ? round($institutional / $assets * 100, 2) : 0,
            'liquidity_ratio' => ($savings + $shortTerm) > 0 ? round($liquid / ($savings + $shortTerm) * 100, 2) : 0,
            'loan_to_deposit' => $deposits > 0 ? round($loans / $deposits * 100, 2) : 0,
        ];
    }

    protected function capitalAdequacy(array $p): array
    {
        $r = $this->prudentialRatios($p['date']);
        $min = fn ($k, $d) => (float) setting("reports.{$k}", $d);
        $rows = [
            ['item' => 'Core capital', 'value' => $r['core_capital'], 'ratio' => null, 'minimum' => null, 'status' => ''],
            ['item' => 'Institutional capital', 'value' => $r['institutional_capital'], 'ratio' => null, 'minimum' => null, 'status' => ''],
            ['item' => 'Total assets', 'value' => $r['total_assets'], 'ratio' => null, 'minimum' => null, 'status' => ''],
            ['item' => 'Total deposits', 'value' => $r['total_deposits'], 'ratio' => null, 'minimum' => null, 'status' => ''],
            ['item' => 'Core capital / total assets', 'value' => null, 'ratio' => $r['core_to_assets'], 'minimum' => $min('min_core_to_assets', 10), 'status' => $r['core_to_assets'] >= $min('min_core_to_assets', 10) ? 'Compliant' : 'BREACH'],
            ['item' => 'Core capital / total deposits', 'value' => null, 'ratio' => $r['core_to_deposits'], 'minimum' => $min('min_core_to_deposits', 8), 'status' => $r['core_to_deposits'] >= $min('min_core_to_deposits', 8) ? 'Compliant' : 'BREACH'],
            ['item' => 'Institutional capital / total assets', 'value' => null, 'ratio' => $r['institutional_to_assets'], 'minimum' => $min('min_institutional_to_assets', 8), 'status' => $r['institutional_to_assets'] >= $min('min_institutional_to_assets', 8) ? 'Compliant' : 'BREACH'],
        ];

        return ['columns' => $this->cols(['item' => 'Item', 'value' => ['KES', 'money'], 'ratio' => ['Ratio %', 'number'], 'minimum' => ['Minimum %', 'number'], 'status' => 'Status']), 'rows' => $rows];
    }

    protected function liquidity(array $p): array
    {
        $r = $this->prudentialRatios($p['date']);
        $min = (float) setting('reports.min_liquidity_ratio', 15);

        return ['columns' => $this->cols(['item' => 'Item', 'value' => ['KES', 'money'], 'ratio' => ['Ratio %', 'number']]), 'rows' => [
            ['item' => 'Liquid assets (cash, bank, M-Pesa, short-term investments)', 'value' => $r['liquid_assets'], 'ratio' => null],
            ['item' => 'Savings deposits and short-term liabilities', 'value' => $r['savings_and_short_term'], 'ratio' => null],
            ['item' => "Liquidity ratio (minimum {$min}%)", 'value' => null, 'ratio' => $r['liquidity_ratio']],
        ]];
    }

    protected function riskClassification(array $p): array
    {
        $rows = \App\Models\ProvisioningClass::orderBy('sort')->get()->map(function ($c) {
            $q = Loan::where('status', 'disbursed')->where('risk_class', $c->code);

            return ['class' => $c->name, 'days' => $c->min_days.' - '.($c->max_days ?? '+'), 'accounts' => $q->count(), 'principal' => money($q->sum('principal_balance')),
                'percent' => (float) $c->provision_percent, 'required' => money($q->sum('principal_balance') * $c->provision_percent / 100), 'held' => money($q->sum('provision_amount'))];
        })->all();

        return ['columns' => $this->cols(['class' => 'Classification', 'days' => 'Days in arrears', 'accounts' => ['No.', 'number'], 'principal' => ['Outstanding', 'money'], 'percent' => ['Provision %', 'number'], 'required' => ['Required provision', 'money'], 'held' => ['Provision held', 'money']]),
            'rows' => $rows, 'totals' => ['accounts' => array_sum(array_column($rows, 'accounts')), 'principal' => money(array_sum(array_column($rows, 'principal'))), 'required' => money(array_sum(array_column($rows, 'required'))), 'held' => money(array_sum(array_column($rows, 'held')))]];
    }

    protected function depositsReturn(array $p): array
    {
        $bands = [[0, 50000], [50000.01, 100000], [100000.01, 300000], [300000.01, 1000000], [1000000.01, null]];
        $rows = [];
        foreach (['deposit' => 'Non-withdrawable deposits', 'savings' => 'Savings deposits'] as $type => $label) {
            foreach ($bands as [$lo, $hi]) {
                $q = Account::where('product_type', $type)->where('status', '!=', 'closed')->where('balance', '>=', $lo)->when($hi, fn ($q) => $q->where('balance', '<=', $hi));
                $rows[] = ['product' => $label, 'band' => number_format($lo).' - '.($hi ? number_format($hi) : 'above'), 'accounts' => $q->count(), 'amount' => money($q->sum('balance'))];
            }
        }
        $rows[] = ['product' => 'Fixed deposits', 'band' => 'All', 'accounts' => \App\Models\FixedDeposit::where('status', 'active')->count(), 'amount' => money(\App\Models\FixedDeposit::where('status', 'active')->sum('principal'))];

        return ['columns' => $this->cols(['product' => 'Product', 'band' => 'Size band (KES)', 'accounts' => ['Accounts', 'number'], 'amount' => ['Amount', 'money']]), 'rows' => $rows];
    }

    protected function insiderLoans(array $p): array
    {
        $rows = Loan::whereIn('status', ['disbursed'])->whereHas('member', fn ($q) => $q->where('is_staff', true)->orWhere('is_board_member', true))->with('member', 'product')->get()
            ->map(fn ($l) => ['loan_no' => $l->loan_no, 'member' => $l->member->full_name, 'role' => $l->member->is_board_member ? 'Board' : 'Staff', 'product' => $l->product->name,
                'approved' => (float) $l->amount_approved, 'balance' => (float) $l->principal_balance, 'class' => $l->risk_class])->all();

        return ['columns' => $this->cols(['loan_no' => 'Loan', 'member' => 'Borrower', 'role' => 'Insider', 'product' => 'Product', 'approved' => ['Approved', 'money'], 'balance' => ['Balance', 'money'], 'class' => 'Class']), 'rows' => $rows];
    }

    protected function taxSchedule(array $p): array
    {
        $rows = [];
        foreach (['excise_payable' => 'Excise duty on fees', 'wht_payable' => 'Withholding tax (dividends, interest, fees)'] as $k => $label) {
            $id = setting("gl.{$k}");
            if (! $id) {
                continue;
            }
            $cr = DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('gl_account_id', $id)->whereBetween('journals.transaction_date', [$p['from'], $p['to']])->sum('credit');
            $dr = DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('gl_account_id', $id)->whereBetween('journals.transaction_date', [$p['from'], $p['to']])->sum('debit');
            $rows[] = ['tax' => $label, 'deducted' => money($cr), 'remitted' => money($dr), 'balance_due' => money(-PostingService::glBalance((int) $id, $p['to']))];
        }

        return ['columns' => $this->cols(['tax' => 'Tax', 'deducted' => ['Deducted in period', 'money'], 'remitted' => ['Remitted', 'money'], 'balance_due' => ['Due to KRA', 'money']]), 'rows' => $rows];
    }

    // ---------------------------------------------------------------- Operational

    protected function membershipRegister(array $p): array
    {
        $rows = Member::with('branch', 'employer')->when($p['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderBy('member_no')->get()
            ->map(fn ($m) => ['member_no' => $m->member_no, 'name' => $m->full_name, 'id_number' => $m->id_number, 'phone' => $m->phone, 'gender' => $m->gender, 'branch' => $m->branch?->name,
                'employer' => $m->employer?->name, 'joined' => $m->joined_date?->toDateString(), 'status' => $m->status])->all();

        return ['columns' => $this->cols(['member_no' => 'Member No', 'name' => 'Name', 'id_number' => 'ID', 'phone' => 'Phone', 'gender' => 'Gender', 'branch' => 'Branch', 'employer' => 'Employer', 'joined' => ['Joined', 'date'], 'status' => 'Status']), 'rows' => $rows];
    }

    protected function kycIncomplete(array $p): array
    {
        $rows = Member::whereNotIn('status', ['withdrawn', 'rejected'])->get()->filter(fn ($m) => ! $m->kra_pin || ! $m->date_of_birth || ! $m->photo_path || $m->aml_risk === 'high' || $m->nominees()->count() === 0)
            ->map(fn ($m) => ['member_no' => $m->member_no, 'name' => $m->full_name, 'missing' => implode(', ', array_filter([! $m->kra_pin ? 'KRA PIN' : null, ! $m->date_of_birth ? 'DOB' : null, ! $m->photo_path ? 'Photo' : null, $m->nominees()->count() === 0 ? 'Nominees' : null])),
                'aml_risk' => $m->aml_risk, 'pep' => $m->is_pep ? 'Yes' : 'No'])->values()->all();

        return ['columns' => $this->cols(['member_no' => 'Member No', 'name' => 'Name', 'missing' => 'Missing KYC', 'aml_risk' => 'AML risk', 'pep' => 'PEP']), 'rows' => $rows];
    }

    protected function accountRegister(string $type): array
    {
        return Account::where('product_type', $type)->where('status', '!=', 'closed')->with('member')->orderByDesc('balance')->get()
            ->map(fn ($a) => ['account_no' => $a->account_no, 'member_no' => $a->member->member_no, 'name' => $a->member->full_name, 'product' => $a->product_name,
                'balance' => (float) $a->balance, 'pledged' => (float) $a->pledged_amount, 'free' => money($a->balance - $a->pledged_amount - $a->hold_amount), 'status' => $a->status])->all();
    }

    protected function shareRegister(array $p): array
    {
        $rows = $this->accountRegister('share');
        $total = array_sum(array_column($rows, 'balance'));
        foreach ($rows as &$r) {
            $r['pct'] = $total > 0 ? round($r['balance'] / $total * 100, 3) : 0;
        }

        return ['columns' => $this->cols(['account_no' => 'Account', 'member_no' => 'Member No', 'name' => 'Name', 'balance' => ['Share capital', 'money'], 'pct' => ['% of total', 'number'], 'status' => 'Status']), 'rows' => $rows, 'totals' => ['balance' => money($total)]];
    }

    protected function depositRegister(array $p): array
    {
        $rows = $this->accountRegister('deposit');

        return ['columns' => $this->cols(['account_no' => 'Account', 'member_no' => 'Member No', 'name' => 'Name', 'balance' => ['Deposits', 'money'], 'pledged' => ['Pledged', 'money'], 'free' => ['Free', 'money'], 'status' => 'Status']),
            'rows' => $rows, 'totals' => ['balance' => money(array_sum(array_column($rows, 'balance'))), 'pledged' => money(array_sum(array_column($rows, 'pledged'))), 'free' => money(array_sum(array_column($rows, 'free')))]];
    }

    protected function savingsBalances(array $p): array
    {
        $rows = $this->accountRegister('savings');

        return ['columns' => $this->cols(['account_no' => 'Account', 'member_no' => 'Member No', 'name' => 'Name', 'product' => 'Product', 'balance' => ['Balance', 'money'], 'free' => ['Available', 'money'], 'status' => 'Status']),
            'rows' => $rows, 'totals' => ['balance' => money(array_sum(array_column($rows, 'balance')))]];
    }

    protected function contributionDefaulters(array $p): array
    {
        $month = Carbon::parse(($p['month'] ?? business_date()->format('Y-m')).'-01');
        $rows = [];
        foreach (Member::where('status', 'active')->with('category')->get() as $m) {
            $dep = $m->account('deposit');
            if (! $dep) {
                continue;
            }
            $expected = max((float) $m->monthly_contribution, (float) ($m->category?->min_monthly_deposit ?? 0), (float) ($dep->productModel()?->min_monthly_contribution ?? 0));
            $paid = (float) $dep->transactions()->whereBetween('transaction_date', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])->sum('credit');
            if ($paid + 0.004 < $expected) {
                $rows[] = ['member_no' => $m->member_no, 'name' => $m->full_name, 'phone' => $m->phone, 'expected' => $expected, 'paid' => $paid, 'shortfall' => money($expected - $paid)];
            }
        }

        return ['columns' => $this->cols(['member_no' => 'Member No', 'name' => 'Name', 'phone' => 'Phone', 'expected' => ['Expected', 'money'], 'paid' => ['Paid', 'money'], 'shortfall' => ['Shortfall', 'money']]), 'rows' => $rows,
            'totals' => ['shortfall' => money(array_sum(array_column($rows, 'shortfall')))]];
    }

    protected function fdRegister(array $p): array
    {
        $rows = \App\Models\FixedDeposit::with('member', 'product')->whereIn('status', ['active', 'pending'])->orderBy('maturity_date')->get()
            ->map(fn ($f) => ['fd_no' => $f->fd_no, 'member' => $f->member->full_name, 'product' => $f->product->name, 'principal' => (float) $f->principal, 'rate' => (float) $f->rate,
                'term' => $f->term_months, 'start' => $f->start_date->toDateString(), 'maturity' => $f->maturity_date->toDateString(), 'accrued' => money($f->accrued_interest), 'status' => $f->status])->all();

        return ['columns' => $this->cols(['fd_no' => 'FD No', 'member' => 'Member', 'product' => 'Product', 'principal' => ['Principal', 'money'], 'rate' => ['Rate %', 'number'], 'term' => ['Months', 'number'], 'start' => ['Start', 'date'], 'maturity' => ['Maturity', 'date'], 'accrued' => ['Accrued', 'money'], 'status' => 'Status']),
            'rows' => $rows, 'totals' => ['principal' => money(array_sum(array_column($rows, 'principal')))]];
    }

    protected function loanRows($q): array
    {
        return $q->with('member', 'product', 'officer')->get()->map(fn ($l) => ['loan_no' => $l->loan_no, 'member_no' => $l->member->member_no, 'name' => $l->member->full_name, 'product' => $l->product->name,
            'disbursed' => $l->disbursement_date?->toDateString(), 'approved' => (float) $l->amount_approved, 'principal' => (float) $l->principal_balance, 'interest' => (float) $l->interest_balance,
            'arrears' => (float) $l->arrears_amount, 'dia' => $l->days_in_arrears, 'class' => $l->risk_class, 'officer' => $l->officer?->name])->all();
    }

    protected function loanPortfolio(array $p): array
    {
        $rows = $this->loanRows(Loan::where('status', 'disbursed')->orderBy('loan_no'));

        return ['columns' => $this->cols(['loan_no' => 'Loan', 'member_no' => 'Member', 'name' => 'Name', 'product' => 'Product', 'disbursed' => ['Disbursed', 'date'], 'approved' => ['Amount', 'money'], 'principal' => ['Principal bal.', 'money'], 'interest' => ['Interest due', 'money'], 'arrears' => ['Arrears', 'money'], 'dia' => ['Days', 'number'], 'class' => 'Class', 'officer' => 'Officer']),
            'rows' => $rows, 'totals' => ['approved' => money(array_sum(array_column($rows, 'approved'))), 'principal' => money(array_sum(array_column($rows, 'principal'))), 'interest' => money(array_sum(array_column($rows, 'interest'))), 'arrears' => money(array_sum(array_column($rows, 'arrears')))]];
    }

    public function parFigures(): array
    {
        $total = (float) Loan::where('status', 'disbursed')->sum('principal_balance');
        $par = fn ($d) => (float) Loan::where('status', 'disbursed')->where('days_in_arrears', '>=', $d)->sum('principal_balance');

        return ['portfolio' => money($total), 'par1' => $total > 0 ? round($par(1) / $total * 100, 2) : 0, 'par30' => $total > 0 ? round($par(30) / $total * 100, 2) : 0,
            'par90' => $total > 0 ? round($par(90) / $total * 100, 2) : 0, 'npl' => $total > 0 ? round($par(91) / $total * 100, 2) : 0];
    }

    protected function par(array $p): array
    {
        $buckets = [['Current', 0, 0], ['1 - 30', 1, 30], ['31 - 60', 31, 60], ['61 - 90', 61, 90], ['91 - 180', 91, 180], ['181 - 360', 181, 360], ['Over 360', 361, null]];
        $total = (float) Loan::where('status', 'disbursed')->sum('principal_balance');
        $rows = [];
        foreach ($buckets as [$label, $lo, $hi]) {
            $q = Loan::where('status', 'disbursed')->where('days_in_arrears', '>=', $lo)->when($hi !== null, fn ($q) => $q->where('days_in_arrears', '<=', $hi));
            $amt = (float) $q->sum('principal_balance');
            $rows[] = ['bucket' => $label, 'loans' => $q->count(), 'principal' => money($amt), 'arrears' => money($q->sum('arrears_amount')), 'pct' => $total > 0 ? round($amt / $total * 100, 2) : 0];
        }
        $f = $this->parFigures();
        $rows[] = ['bucket' => "PAR1 {$f['par1']}% | PAR30 {$f['par30']}% | PAR90 {$f['par90']}%", 'loans' => null, 'principal' => null, 'arrears' => null, 'pct' => null, 'bold' => true];

        return ['columns' => $this->cols(['bucket' => 'Days in arrears', 'loans' => ['Loans', 'number'], 'principal' => ['Principal', 'money'], 'arrears' => ['Arrears', 'money'], 'pct' => ['% of portfolio', 'number']]), 'rows' => $rows];
    }

    protected function loanPipeline(array $p): array
    {
        $rows = Loan::whereBetween('application_date', [$p['from'], $p['to']])->with('member', 'product')->orderByDesc('id')->get()
            ->map(fn ($l) => ['loan_no' => $l->loan_no, 'name' => $l->member->full_name, 'product' => $l->product->name, 'channel' => $l->channel, 'applied' => (float) $l->amount_applied,
                'recommended' => (float) $l->amount_recommended, 'approved' => (float) $l->amount_approved, 'date' => $l->application_date->toDateString(), 'status' => $l->status])->all();

        return ['columns' => $this->cols(['loan_no' => 'Loan', 'name' => 'Member', 'product' => 'Product', 'channel' => 'Channel', 'applied' => ['Applied', 'money'], 'recommended' => ['Recommended', 'money'], 'approved' => ['Approved', 'money'], 'date' => ['Date', 'date'], 'status' => 'Status']), 'rows' => $rows];
    }

    protected function disbursements(array $p): array
    {
        $rows = Loan::whereBetween('disbursement_date', [$p['from'], $p['to']])->with('member', 'product')->get()
            ->map(fn ($l) => ['loan_no' => $l->loan_no, 'name' => $l->member->full_name, 'product' => $l->product->name, 'date' => $l->disbursement_date->toDateString(), 'amount' => (float) $l->amount_approved,
                'charges' => (float) $l->charges_deducted, 'topup' => (float) $l->topup_cleared_amount, 'net' => (float) $l->net_disbursed, 'channel' => $l->disbursement_channel])->all();

        return ['columns' => $this->cols(['loan_no' => 'Loan', 'name' => 'Member', 'product' => 'Product', 'date' => ['Date', 'date'], 'amount' => ['Amount', 'money'], 'charges' => ['Charges', 'money'], 'topup' => ['Top-up cleared', 'money'], 'net' => ['Net', 'money'], 'channel' => 'Channel']),
            'rows' => $rows, 'totals' => ['amount' => money(array_sum(array_column($rows, 'amount'))), 'net' => money(array_sum(array_column($rows, 'net')))]];
    }

    protected function repaymentsDue(array $p): array
    {
        $rows = \App\Models\LoanSchedule::whereBetween('due_date', [$p['from'], $p['to']])->where('status', '!=', 'paid')->whereHas('loan', fn ($q) => $q->where('status', 'disbursed'))->with('loan.member')->orderBy('due_date')->get()
            ->map(fn ($s) => ['due' => $s->due_date->toDateString(), 'loan_no' => $s->loan->loan_no, 'name' => $s->loan->member->full_name, 'phone' => $s->loan->member->phone, 'method' => $s->loan->repayment_method,
                'due_amount' => money($s->total_due - $s->principal_paid - $s->interest_paid)])->all();

        return ['columns' => $this->cols(['due' => ['Due date', 'date'], 'loan_no' => 'Loan', 'name' => 'Member', 'phone' => 'Phone', 'method' => 'Method', 'due_amount' => ['Amount due', 'money']]), 'rows' => $rows,
            'totals' => ['due_amount' => money(array_sum(array_column($rows, 'due_amount')))]];
    }

    protected function guarantorRegister(array $p): array
    {
        $rows = \App\Models\LoanGuarantor::with('loan.member', 'guarantor')->whereIn('status', ['accepted', 'pending'])->get()
            ->map(fn ($g) => ['guarantor' => $g->guarantor->member_no.' '.$g->guarantor->full_name, 'loan_no' => $g->loan->loan_no, 'borrower' => $g->loan->member->full_name, 'amount' => (float) $g->amount,
                'released' => (float) $g->released_amount, 'locked' => money($g->amount - $g->released_amount - $g->recovered_amount), 'status' => $g->status, 'loan_status' => $g->loan->status])->all();

        return ['columns' => $this->cols(['guarantor' => 'Guarantor', 'loan_no' => 'Loan', 'borrower' => 'Borrower', 'amount' => ['Pledged', 'money'], 'released' => ['Released', 'money'], 'locked' => ['Still locked', 'money'], 'status' => 'Status', 'loan_status' => 'Loan status']), 'rows' => $rows];
    }

    protected function topBorrowers(array $p): array
    {
        $core = $this->prudentialRatios()['core_capital'];
        $rows = Loan::where('status', 'disbursed')->select('member_id', DB::raw('SUM(principal_balance) bal'), DB::raw('COUNT(*) n'))->groupBy('member_id')->orderByDesc('bal')->limit(20)->get()
            ->map(fn ($r) => ['member' => Member::find($r->member_id)?->full_name, 'loans' => $r->n, 'balance' => money($r->bal), 'pct_core' => $core > 0 ? round($r->bal / $core * 100, 2) : null])->all();

        return ['columns' => $this->cols(['member' => 'Borrower', 'loans' => ['Loans', 'number'], 'balance' => ['Outstanding', 'money'], 'pct_core' => ['% of core capital', 'number']]), 'rows' => $rows];
    }

    protected function mpesaReceipts(array $p): array
    {
        $rows = MpesaTransaction::whereBetween(DB::raw('DATE(created_at)'), [$p['from'], $p['to']])->orderByDesc('id')->get()
            ->map(fn ($t) => ['time' => $t->trans_time?->toDateTimeString(), 'receipt' => $t->trans_id, 'source' => $t->source, 'amount' => (float) $t->amount, 'bill_ref' => $t->bill_ref, 'payer' => $t->payer_name, 'resolved' => $t->resolved_target, 'status' => $t->status])->all();

        return ['columns' => $this->cols(['time' => 'Time', 'receipt' => 'Receipt', 'source' => 'Source', 'amount' => ['Amount', 'money'], 'bill_ref' => 'Account ref', 'payer' => 'Payer', 'resolved' => 'Posted to', 'status' => 'Status']),
            'rows' => $rows, 'totals' => ['amount' => money(array_sum(array_column($rows, 'amount')))]];
    }

    protected function suspenseAgeing(array $p): array
    {
        $rows = MpesaTransaction::where('status', 'suspense')->orderBy('created_at')->get()->map(fn ($t) => ['receipt' => $t->trans_id, 'date' => $t->created_at->toDateString(), 'age_days' => (int) $t->created_at->diffInDays(now()),
            'amount' => (float) $t->amount, 'bill_ref' => $t->bill_ref, 'payer' => $t->payer_name, 'note' => $t->notes])->all();

        return ['columns' => $this->cols(['receipt' => 'Receipt', 'date' => ['Date', 'date'], 'age_days' => ['Age (days)', 'number'], 'amount' => ['Amount', 'money'], 'bill_ref' => 'Typed reference', 'payer' => 'Payer', 'note' => 'Note']), 'rows' => $rows,
            'totals' => ['amount' => money(array_sum(array_column($rows, 'amount')))]];
    }

    protected function b2cPayouts(array $p): array
    {
        $rows = \App\Models\MpesaB2cRequest::whereBetween(DB::raw('DATE(created_at)'), [$p['from'], $p['to']])->with('member')->orderByDesc('id')->get()
            ->map(fn ($b) => ['date' => $b->created_at->toDateTimeString(), 'ref' => $b->internal_ref, 'type' => $b->originator_type, 'member' => $b->member?->full_name, 'phone' => $b->phone, 'amount' => (float) $b->amount, 'receipt' => $b->mpesa_receipt, 'status' => $b->status, 'result' => $b->result_desc])->all();

        return ['columns' => $this->cols(['date' => 'Date', 'ref' => 'Ref', 'type' => 'Type', 'member' => 'Member', 'phone' => 'Phone', 'amount' => ['Amount', 'money'], 'receipt' => 'Receipt', 'status' => 'Status', 'result' => 'Result']), 'rows' => $rows];
    }

    protected function tellerJournal(array $p): array
    {
        $rows = \App\Models\TellerTransaction::where('business_date', $p['date'])->with('member', 'till', 'user')->orderBy('id')->get()
            ->map(fn ($t) => ['receipt' => $t->receipt_no, 'till' => $t->till->code, 'teller' => $t->user->name, 'member' => $t->member?->full_name, 'type' => $t->type, 'amount' => (float) $t->amount, 'charge' => (float) $t->charge, 'large' => $t->large_cash_flag ? 'YES' : '', 'status' => $t->status])->all();

        return ['columns' => $this->cols(['receipt' => 'Receipt', 'till' => 'Till', 'teller' => 'Teller', 'member' => 'Member', 'type' => 'Type', 'amount' => ['Amount', 'money'], 'charge' => ['Charge', 'money'], 'large' => 'Large cash', 'status' => 'Status']), 'rows' => $rows];
    }

    protected function feeIncome(array $p): array
    {
        $rows = \App\Models\Charge::with('incomeGl')->get()->map(function ($c) use ($p) {
            $amt = DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('gl_account_id', $c->income_gl_id)
                ->where('journal_lines.narration', $c->name)->whereBetween('journals.transaction_date', [$p['from'], $p['to']])->sum(DB::raw('credit - debit'));

            return ['code' => $c->code, 'name' => $c->name, 'gl' => $c->incomeGl->code, 'amount' => money($amt)];
        })->all();

        return ['columns' => $this->cols(['code' => 'Code', 'name' => 'Charge', 'gl' => 'GL', 'amount' => ['Income', 'money']]), 'rows' => $rows, 'totals' => ['amount' => money(array_sum(array_column($rows, 'amount')))]];
    }

    protected function fixedAssets(array $p): array
    {
        $rows = \App\Models\FixedAsset::with('category', 'branch')->orderBy('tag_no')->get()->map(fn ($a) => ['tag' => $a->tag_no, 'name' => $a->name, 'category' => $a->category->name, 'branch' => $a->branch?->name,
            'acquired' => $a->acquisition_date->toDateString(), 'cost' => (float) $a->cost, 'accum' => (float) $a->accumulated_depreciation, 'nbv' => money($a->cost + $a->revaluation_amount - $a->accumulated_depreciation), 'status' => $a->status])->all();

        return ['columns' => $this->cols(['tag' => 'Tag', 'name' => 'Asset', 'category' => 'Category', 'branch' => 'Branch', 'acquired' => ['Acquired', 'date'], 'cost' => ['Cost', 'money'], 'accum' => ['Acc. depreciation', 'money'], 'nbv' => ['NBV', 'money'], 'status' => 'Status']),
            'rows' => $rows, 'totals' => ['cost' => money(array_sum(array_column($rows, 'cost'))), 'nbv' => money(array_sum(array_column($rows, 'nbv')))]];
    }

    protected function auditTrail(array $p): array
    {
        $rows = AuditLog::with('user')->whereBetween(DB::raw('DATE(created_at)'), [$p['from'], $p['to']])->orderByDesc('id')->limit(2000)->get()
            ->map(fn ($a) => ['time' => $a->created_at->toDateTimeString(), 'user' => $a->user?->username, 'event' => $a->event, 'module' => $a->module, 'record' => $a->auditable_type.' #'.$a->auditable_id,
                'changes' => $a->new_values ? substr(json_encode($a->new_values), 0, 180) : $a->description, 'ip' => $a->ip_address])->all();

        return ['columns' => $this->cols(['time' => 'Time', 'user' => 'User', 'event' => 'Event', 'module' => 'Module', 'record' => 'Record', 'changes' => 'Changes', 'ip' => 'IP']), 'rows' => $rows];
    }

    protected function userAccess(array $p): array
    {
        $rows = \App\Models\User::with('roles', 'branch')->get()->map(fn ($u) => ['username' => $u->username, 'name' => $u->name, 'branch' => $u->branch?->name, 'roles' => $u->roles->pluck('name')->join(', '),
            'active' => $u->is_active ? 'Yes' : 'No', 'last_login' => $u->last_login_at?->toDateTimeString(), '2fa' => $u->two_factor_enabled ? 'Yes' : 'No'])->all();

        return ['columns' => $this->cols(['username' => 'Username', 'name' => 'Name', 'branch' => 'Branch', 'roles' => 'Roles', 'active' => 'Active', 'last_login' => 'Last login', '2fa' => '2FA']), 'rows' => $rows];
    }

    protected function smsLog(array $p): array
    {
        $rows = \App\Models\NotificationLog::whereBetween(DB::raw('DATE(created_at)'), [$p['from'], $p['to']])->orderByDesc('id')->limit(2000)->get()
            ->map(fn ($n) => ['time' => $n->created_at->toDateTimeString(), 'event' => $n->event, 'recipient' => $n->recipient, 'message' => $n->message, 'status' => $n->status])->all();

        return ['columns' => $this->cols(['time' => 'Time', 'event' => 'Event', 'recipient' => 'Recipient', 'message' => 'Message', 'status' => 'Status']), 'rows' => $rows];
    }

    // ---------------------------------------------------------------- Dashboard

    public function dashboard(): array
    {
        $r = $this->prudentialRatios();
        $par = $this->parFigures();
        $date = business_date();
        $sumType = fn ($t) => (float) Account::where('product_type', $t)->where('status', '!=', 'closed')->sum('balance');
        $months = collect(range(5, 0))->map(function ($i) use ($date) {
            $m = $date->copy()->subMonthsNoOverflow($i);
            $s = $m->copy()->startOfMonth()->toDateString();
            $e = $m->copy()->endOfMonth()->toDateString();

            return [
                'month' => $m->format('M y'),
                'deposits' => money(\App\Models\AccountTransaction::whereBetween('transaction_date', [$s, $e])->whereHas('account', fn ($q) => $q->where('product_type', 'deposit'))->sum('credit')),
                'mpesa' => money(MpesaTransaction::whereBetween(DB::raw('DATE(created_at)'), [$s, $e])->sum('amount')),
                'disbursed' => money(Loan::whereBetween('disbursement_date', [$s, $e])->sum('amount_approved')),
                'members' => Member::whereBetween('joined_date', [$s, $e])->count(),
            ];
        })->values();
        $active = Member::where('status', 'active')->count();
        [$t] = $this->typeTotals($date->toDateString(), $date->copy()->startOfYear()->toDateString());

        return [
            'business_date' => $date->toDateString(),
            'licence' => setting('institution.licence_category', 'DT'),
            'kpis' => [
                'total_assets' => $r['total_assets'], 'share_capital' => money($sumType('share')), 'deposits' => money($sumType('deposit')), 'savings' => money($sumType('savings')),
                'loans' => $par['portfolio'], 'par30' => $par['par30'], 'npl' => $par['npl'],
                'core_to_assets' => $r['core_to_assets'], 'core_to_deposits' => $r['core_to_deposits'], 'liquidity_ratio' => $r['liquidity_ratio'], 'loan_to_deposit' => $r['loan_to_deposit'],
                'mpesa_today' => money(MpesaTransaction::whereDate('created_at', today())->sum('amount')),
                'suspense_count' => MpesaTransaction::where('status', 'suspense')->count(),
                'suspense_amount' => money(MpesaTransaction::where('status', 'suspense')->sum('amount')),
                'members_active' => $active, 'members_total' => Member::whereNotIn('status', ['rejected'])->count(),
                'active_ratio' => Member::count() ? round($active / max(1, Member::whereNotIn('status', ['withdrawn', 'rejected', 'applicant'])->count()) * 100, 1) : 0,
                'cost_to_income' => $t['income'] > 0 ? round($t['expense'] / $t['income'] * 100, 1) : 0,
                'loans_pending' => Loan::whereIn('status', ['applied', 'appraised', 'pending_approval'])->count(),
                'approvals_pending' => \App\Models\ApprovalRequest::where('status', 'pending')->count(),
                'avg_turnaround_days' => round((float) Loan::whereNotNull('approval_date')->where('application_date', '>=', $date->copy()->subDays(90))->get()->avg(fn ($l) => $l->application_date->diffInDays($l->approval_date)), 1),
            ],
            'thresholds' => ['core_to_assets' => (float) setting('reports.min_core_to_assets', 10), 'core_to_deposits' => (float) setting('reports.min_core_to_deposits', 8),
                'liquidity_ratio' => (float) setting('reports.min_liquidity_ratio', 15), 'par30' => (float) setting('reports.max_par30', 5)],
            'trend' => $months,
            'portfolio_by_class' => \App\Models\ProvisioningClass::orderBy('sort')->get()->map(fn ($c) => ['class' => $c->name, 'amount' => money(Loan::where('status', 'disbursed')->where('risk_class', $c->code)->sum('principal_balance'))]),
            'analytics' => $this->analytics(),
            'portfolio_by_product' => Loan::where('status', 'disbursed')->join('loan_products', 'loan_products.id', '=', 'loans.loan_product_id')->groupBy('loan_products.name')->select('loan_products.name', DB::raw('SUM(principal_balance) amount'))->get(),
        ];
    }

    /** Extra dashboard analytics: flows, income, risk ageing, pipeline, channels, members, branches. */
    public function analytics(): array
    {
        $date = business_date();
        $months = collect(range(11, 0))->map(fn ($i) => $date->copy()->subMonthsNoOverflow($i));
        $range = fn ($m) => [$m->copy()->startOfMonth()->toDateString(), $m->copy()->endOfMonth()->toDateString()];
        $acctFlow = fn ($types, $col, $s, $e) => (float) \App\Models\AccountTransaction::whereBetween('transaction_date', [$s, $e])
            ->whereHas('account', fn ($q) => $q->whereIn('product_type', (array) $types))->sum($col);

        $flows = $months->map(function ($m) use ($range, $acctFlow) {
            [$s, $e] = $range($m);
            $lt = DB::table('loan_transactions')->whereBetween('transaction_date', [$s, $e]);

            return [
                'month' => $m->format('M y'),
                'disbursed' => money((clone $lt)->where('type', 'disbursement')->sum('amount')),
                'collected' => money((clone $lt)->where('type', 'repayment')->sum('amount')),
                'interest' => money((clone $lt)->where('type', 'repayment')->sum('interest')),
                'savings_in' => money($acctFlow(['deposit', 'savings', 'share'], 'credit', $s, $e)),
                'savings_out' => money($acctFlow(['deposit', 'savings', 'share'], 'debit', $s, $e)),
            ];
        })->values();

        $income = $months->slice(-6)->map(function ($m) use ($range) {
            [$s, $e] = $range($m);
            [$t] = $this->typeTotals($e, $s);

            return ['month' => $m->format('M y'), 'income' => money($t['income']), 'expense' => money($t['expense']), 'surplus' => money($t['income'] - $t['expense'])];
        })->values();

        $loans = Loan::where('status', 'disbursed')->get(['id', 'principal_balance', 'arrears_amount', 'days_in_arrears', 'branch_id', 'loan_product_id']);
        $buckets = [['Current', 0, 0], ['1–30 days', 1, 30], ['31–60 days', 31, 60], ['61–90 days', 61, 90], ['91–180 days', 91, 180], ['Over 180 days', 181, PHP_INT_MAX]];
        $ageing = collect($buckets)->map(function ($b) use ($loans) {
            $in = $loans->filter(fn ($l) => $l->days_in_arrears >= $b[1] && $l->days_in_arrears <= $b[2]);

            return ['bucket' => $b[0], 'loans' => $in->count(), 'balance' => money($in->sum('principal_balance')), 'arrears' => money($in->sum('arrears_amount'))];
        })->values();

        $stages = ['applied' => 'Applied', 'appraised' => 'Appraised', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'offer_accepted' => 'Offer accepted'];
        $pipeline = collect($stages)->map(fn ($label, $st) => ['stage' => $label, 'count' => Loan::where('status', $st)->count(), 'amount' => money(Loan::where('status', $st)->sum(DB::raw('COALESCE(amount_recommended, amount_applied)')))])->values()
            ->push(['stage' => 'Disbursed (this month)', 'count' => Loan::where('disbursement_date', '>=', $date->copy()->startOfMonth())->count(), 'amount' => money(Loan::where('disbursement_date', '>=', $date->copy()->startOfMonth())->sum('amount_approved'))]);

        // Collection efficiency over the last 90 days: paid on installments that fell due / amount due.
        $due = DB::table('loan_schedules')->whereBetween('due_date', [$date->copy()->subDays(90)->toDateString(), $date->toDateString()])
            ->selectRaw('SUM(total_due) due, SUM(principal_paid + interest_paid) paid')->first();
        $collection = $due && $due->due > 0 ? round(min(100, $due->paid / $due->due * 100), 1) : null;

        $channelNames = ['mpesa' => 'M-Pesa', 'fosa' => 'FOSA transfer', 'teller' => 'Teller counter', 'checkoff' => 'Check-off', 'bank' => 'Bank', 'ussd' => 'USSD', 'portal' => 'Member portal', 'app' => 'Mobile app', 'group' => 'Group'];
        $channels = DB::table('account_transactions')->where('transaction_date', '>=', $date->copy()->subDays(90)->toDateString())
            ->selectRaw("COALESCE(channel, 'system') ch, COUNT(*) n, SUM(credit + debit) amount")->groupBy('ch')->orderByDesc('amount')->get()
            ->map(fn ($r) => ['channel' => $channelNames[$r->ch] ?? ($r->ch === 'system' ? 'System / journals' : ucfirst($r->ch)), 'count' => (int) $r->n, 'amount' => money($r->amount)]);

        $members = Member::whereNotIn('status', ['rejected', 'withdrawn', 'deceased'])->get(['id', 'gender', 'date_of_birth', 'branch_id', 'status']);
        $bands = [['Under 25', 0, 24], ['25–34', 25, 34], ['35–44', 35, 44], ['45–54', 45, 54], ['55–64', 55, 64], ['65 and over', 65, 200]];
        $ages = collect($bands)->map(fn ($b) => ['band' => $b[0], 'members' => $members->filter(function ($m) use ($b, $date) {
            if (! $m->date_of_birth) {
                return false;
            }
            $a = Carbon::parse($m->date_of_birth)->diffInYears($date);

            return $a >= $b[1] && $a <= $b[2];
        })->count()])->values();
        $gender = $members->groupBy(fn ($m) => $m->gender ?: 'not recorded')->map(fn ($g, $k) => ['gender' => ucfirst($k), 'members' => $g->count()])->values();

        $deposits = Account::whereIn('product_type', ['deposit', 'savings'])->where('status', '!=', 'closed')->get(['branch_id', 'member_id', 'balance']);
        $branches = DB::table('branches')->orderBy('name')->get(['id', 'name'])->map(function ($b) use ($members, $deposits, $loans) {
            $bl = $loans->where('branch_id', $b->id);
            $portfolio = (float) $bl->sum('principal_balance');
            $risk = (float) $bl->where('days_in_arrears', '>', 30)->sum('principal_balance');

            return ['branch' => $b->name, 'members' => $members->where('branch_id', $b->id)->count(), 'deposits' => money($deposits->where('branch_id', $b->id)->sum('balance')),
                'loans' => money($portfolio), 'par30' => $portfolio > 0 ? round($risk / $portfolio * 100, 1) : 0];
        })->values();

        $mix = Account::where('status', '!=', 'closed')->selectRaw('product_type, SUM(balance) amount')->groupBy('product_type')->get()
            ->map(fn ($r) => ['name' => ['deposit' => 'BOSA deposits', 'savings' => 'FOSA savings', 'share' => 'Share capital', 'fd' => 'Fixed deposits'][$r->product_type] ?? ucfirst($r->product_type), 'amount' => money($r->amount)])
            ->sortByDesc('amount')->values();

        $avgPortfolio = (float) $loans->sum('principal_balance');
        [$ytd] = $this->typeTotals($date->toDateString(), $date->copy()->startOfYear()->toDateString());
        $interest12 = (float) $flows->sum('interest');

        return [
            'flows' => $flows, 'income' => $income, 'ageing' => $ageing, 'pipeline' => $pipeline, 'channels' => $channels,
            'ages' => $ages, 'gender' => $gender, 'branches' => $branches, 'funding_mix' => $mix,
            'kpis' => [
                'collection_efficiency' => $collection,
                'portfolio_yield' => $avgPortfolio > 0 ? round($interest12 / $avgPortfolio * 100, 1) : 0,
                'avg_loan' => $loans->count() ? money($avgPortfolio / $loans->count()) : 0,
                'avg_deposit' => $members->count() ? money($deposits->sum('balance') / max(1, $members->count())) : 0,
                'borrowers_ratio' => $members->count() ? round(Loan::where('status', 'disbursed')->distinct('member_id')->count('member_id') / $members->count() * 100, 1) : 0,
                'net_flow_12m' => money($flows->sum('savings_in') - $flows->sum('savings_out')),
                'surplus_ytd' => money($ytd['income'] - $ytd['expense']),
            ],
        ];
    }
}
