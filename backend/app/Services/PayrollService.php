<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Employee;
use App\Models\Member;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\SalaryCard;
use App\Models\SalaryHead;
use App\Models\SalaryPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Module 20: payroll. Salary cards link employees to salary groups; processing computes
 * payslips (earnings, statutory deductions, SACCO deductions); closing posts one balanced
 * journal and pays net salaries into the employees' FOSA accounts or salaries payable.
 *
 * Statutory rates come from Setup > Statutory Rates (hr.* settings) so the System
 * Administrator can update them when KRA / NSSF / SHA rates change.
 */
class PayrollService
{
    public function __construct(protected PostingService $posting, protected AccountService $accounts) {}

    protected function round(float $v, string $mode): float
    {
        return match ($mode) {
            'away_from_zero' => round($v, 0, PHP_ROUND_HALF_UP),
            'to_even' => round($v, 0, PHP_ROUND_HALF_EVEN),
            default => round($v, 2),
        };
    }

    /** PAYE before relief from progressive monthly bands [[band width, rate%], ..., [null, rate%]]. */
    public function payeOn(float $taxable): float
    {
        $bands = (array) setting('hr.paye_bands', [[24000, 10], [8333, 25], [467667, 30], [300000, 32.5], [null, 35]]);
        $tax = 0;
        $left = max(0, $taxable);
        foreach ($bands as [$width, $rate]) {
            $slice = $width === null ? $left : min($left, (float) $width);
            $tax += $slice * (float) $rate / 100;
            $left -= $slice;
            if ($left <= 0) {
                break;
            }
        }

        return money($tax);
    }

    /** @return array{lines: array, totals: array, warning: ?string} */
    public function compute(SalaryCard $card, SalaryPeriod $period): array
    {
        $group = $card->group()->with('lines.head')->firstOrFail();
        $lines = [];
        $basicLine = $group->lines->first(fn ($l) => $l->head?->category === 'basic');
        $basic = (float) ($card->basic_pay ?? $basicLine?->value ?? 0);
        $basicHead = $basicLine?->head ?? SalaryHead::where('category', 'basic')->first();
        if ($basic > 0) {
            $lines[] = ['head' => $basicHead, 'name' => $basicHead?->name ?? 'Basic Salary', 'type' => 'earning', 'category' => 'basic', 'amount' => money($basic), 'taxable' => true];
        }

        // Group earnings and non-statutory deductions
        $statutory = ['paye', 'nssf', 'shif', 'housing_levy'];
        foreach ($group->lines as $l) {
            $h = $l->head;
            if (! $h || ! $h->is_active || $h->category === 'basic' || in_array($h->category, $statutory, true)) {
                continue;
            }
            $amt = $l->value_type === 'percent_of_basic' ? $basic * (float) $l->value / 100 : (float) $l->value;
            $amt = $this->round($amt, $l->rounding ?? 'none');
            if ($amt <= 0) {
                continue;
            }
            $lines[] = ['head' => $h, 'name' => $h->name, 'type' => $h->type, 'category' => $h->category, 'amount' => money($amt), 'taxable' => $h->type === 'earning' && $h->is_taxable];
        }

        $gross = money(array_sum(array_map(fn ($l) => $l['type'] === 'earning' ? $l['amount'] : 0, $lines)));
        $taxableGross = money(array_sum(array_map(fn ($l) => $l['type'] === 'earning' && $l['taxable'] ? $l['amount'] : 0, $lines)));

        // Statutory deductions
        $nssfRate = (float) setting('hr.nssf_rate', 6) / 100;
        $nssfUpper = (float) setting('hr.nssf_upper_limit', 108000);
        $nssf = money(min($gross, $nssfUpper) * $nssfRate);
        $shif = $gross > 0 ? money(max($gross * (float) setting('hr.shif_rate', 2.75) / 100, (float) setting('hr.shif_minimum', 300))) : 0;
        $housing = money($gross * (float) setting('hr.housing_levy_rate', 1.5) / 100);
        $pension = money(array_sum(array_map(fn ($l) => $l['category'] === 'pension' ? $l['amount'] : 0, $lines)));
        $pensionRelief = min($nssf + $pension, (float) $period->max_pension_relief);
        $deductible = $pensionRelief + (setting('hr.shif_deductible', true) ? $shif : 0) + (setting('hr.housing_levy_deductible', true) ? $housing : 0);
        $taxable = money(max(0, $taxableGross - $deductible - ($card->tax_exempt ? 0 : (float) $card->exempt_amount)));
        $paye = $card->tax_exempt ? 0 : money(max(0, $this->payeOn($taxable) - (float) $period->tax_relief));

        $head = fn (string $cat) => SalaryHead::where('category', $cat)->where('is_active', true)->first();
        foreach ([['paye', 'PAYE', $paye], ['nssf', 'NSSF (employee)', $nssf], ['shif', 'SHIF', $shif], ['housing_levy', 'Affordable Housing Levy (employee)', $housing]] as [$cat, $name, $amt]) {
            if ($amt > 0) {
                $h = $head($cat);
                $lines[] = ['head' => $h, 'name' => $h?->name ?? $name, 'type' => 'deduction', 'category' => $cat, 'amount' => $amt, 'taxable' => false];
            }
        }
        // Employer contributions (cost to the SACCO, not deducted from pay)
        $employer = [];
        if (setting('hr.employer_matches_nssf', true) && $nssf > 0) {
            $employer[] = ['head' => $head('nssf'), 'name' => 'NSSF (employer)', 'type' => 'employer', 'category' => 'nssf', 'amount' => $nssf];
        }
        if (setting('hr.employer_matches_housing_levy', true) && $housing > 0) {
            $employer[] = ['head' => $head('housing_levy'), 'name' => 'Housing Levy (employer)', 'type' => 'employer', 'category' => 'housing_levy', 'amount' => $housing];
        }

        $deductions = money(array_sum(array_map(fn ($l) => $l['type'] === 'deduction' ? $l['amount'] : 0, $lines)));
        $net = money($gross - $deductions);
        $warning = null;
        $memberDeductions = array_filter($lines, fn ($l) => in_array($l['category'], ['member_deposit', 'share_capital', 'loan_repayment'], true));
        if ($memberDeductions && ! $card->employee?->member_id) {
            $warning = 'SACCO deductions but the employee is not linked to a member record (held in salaries payable).';
        }
        if ($net < 0) {
            $warning = 'Deductions exceed gross pay.';
        } elseif ($gross > 0 && $net < $basic * (float) setting('hr.min_net_pay_fraction', 1 / 3)) {
            $warning = 'Net pay is below one third of basic pay.';
        }

        return ['lines' => array_merge($lines, $employer), 'warning' => $warning, 'totals' => [
            'basic' => money($basic), 'gross' => $gross, 'taxable' => $taxable, 'paye' => $paye, 'total_deductions' => $deductions, 'net' => $net,
            'employer_cost' => money($gross + array_sum(array_column($employer, 'amount'))),
        ]];
    }

    /** Compute payslips for the period, limited to the chosen salary groups / branches / departments. */
    public function process(SalaryPeriod $period, array $filters): array
    {
        if (! in_array($period->status, ['open', 'processed'], true)) {
            throw new BusinessException("Salary period {$period->label} is {$period->status}; it cannot be processed.");
        }
        if (empty($filters['salary_group_ids'])) {
            throw new BusinessException('Choose at least one salary group to process.');
        }

        return DB::transaction(function () use ($period, $filters) {
            $cards = SalaryCard::with('employee')->where('is_locked', false)->whereIn('salary_group_id', $filters['salary_group_ids'])
                ->whereHas('employee', fn ($q) => $q->where('status', 'active')->where('is_locked', false)
                    ->when($filters['branch_ids'] ?? null, fn ($q, $v) => $q->whereIn('branch_id', $v))
                    ->when($filters['department_ids'] ?? null, fn ($q, $v) => $q->whereIn('department_id', $v)))
                ->get();
            if ($cards->isEmpty()) {
                throw new BusinessException('No unlocked salary cards match the selection.');
            }
            Payslip::where('salary_period_id', $period->id)->delete();
            $sum = ['count' => 0, 'gross' => 0, 'net' => 0, 'paye' => 0, 'warnings' => 0];
            foreach ($cards as $card) {
                $c = $this->compute($card, $period);
                $slip = Payslip::create(['salary_period_id' => $period->id, 'employee_id' => $card->employee_id, 'salary_card_id' => $card->id, 'salary_group_id' => $card->salary_group_id,
                    'status' => $c['warning'] ? 'warning' : 'processed', 'warning' => $c['warning']] + $c['totals']);
                foreach ($c['lines'] as $l) {
                    PayslipLine::create(['payslip_id' => $slip->id, 'salary_head_id' => $l['head']?->id, 'name' => $l['name'], 'type' => $l['type'], 'category' => $l['category'],
                        'amount' => $l['amount'], 'gl_account_id' => $l['head']?->gl_account_id]);
                }
                $sum['count']++;
                $sum['gross'] += $c['totals']['gross'];
                $sum['net'] += $c['totals']['net'];
                $sum['paye'] += $c['totals']['paye'];
                $sum['warnings'] += $c['warning'] ? 1 : 0;
            }
            $period->update(['status' => 'processed', 'filters' => $filters, 'processed_at' => now(), 'processed_by' => staff_id()]);

            return array_map(fn ($v) => is_float($v) ? money($v) : $v, $sum);
        });
    }

    /** Post the payroll journal and close the period (after maker-checker approval). Irreversible. */
    public function close(SalaryPeriod $period, ?string $remarks = null): string
    {
        if ($period->status !== 'closing') {
            throw new BusinessException('Only a processed period submitted for closing can be posted.');
        }
        $slips = Payslip::with('lines', 'employee')->where('salary_period_id', $period->id)->get();
        if ($slips->contains(fn ($s) => $s->net < 0)) {
            throw new BusinessException('Some payslips have negative net pay. Fix the salary cards and process again.');
        }

        return DB::transaction(function () use ($period, $slips, $remarks) {
            $lines = [];
            $loanApps = [];
            $add = function (int|string $gl, float $dr, float $cr, string $narr, array $x = []) use (&$lines) {
                if ($dr > 0 || $cr > 0) {
                    $lines[] = ['gl' => $gl, 'debit' => money($dr), 'credit' => money($cr), 'narration' => $narr] + $x;
                }
            };
            $glFor = fn ($l, string $fallback) => $l->gl_account_id ?: $fallback;
            foreach ($slips as $s) {
                $who = "{$s->employee->employee_no} {$s->employee->full_name}";
                $member = $s->employee->member_id ? Member::find($s->employee->member_id) : null;
                foreach ($s->lines as $l) {
                    $amt = (float) $l->amount;
                    if ($l->type === 'earning') {
                        $add($glFor($l, '@salaries_expense'), $amt, 0, "{$l->name} - {$who}");
                    } elseif ($l->type === 'employer') {
                        $add('@employer_contributions_expense', $amt, 0, "{$l->name} - {$who}");
                        $add($l->category === 'nssf' ? '@nssf_payable' : '@housing_levy_payable', 0, $amt, "{$l->name} - {$who}");
                    } elseif (in_array($l->category, ['member_deposit', 'share_capital', 'loan_repayment'], true) && $member) {
                        $target = ['member_deposit' => 'deposit', 'share_capital' => 'share', 'loan_repayment' => 'loan'][$l->category];
                        [$credits, $apps] = $this->accounts->allocationLines($member, $target, null, $amt);
                        $lines = array_merge($lines, $credits);
                        $loanApps = array_merge($loanApps, $apps);
                    } else {
                        $fallback = ['paye' => '@paye_payable', 'nssf' => '@nssf_payable', 'shif' => '@shif_payable', 'housing_levy' => '@housing_levy_payable'][$l->category] ?? '@salaries_payable';
                        $add($glFor($l, $fallback), 0, $amt, "{$l->name} - {$who}");
                    }
                }
                // Net pay
                $acc = $s->employee->pay_mode === 'savings' ? $s->employee->savingsAccount : null;
                if ($acc && $s->net > 0) {
                    $lines[] = ['gl' => $acc->glAccountId(), 'credit' => money($s->net), 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => "Salary {$period->label}"];
                } else {
                    $add('@salaries_payable', 0, (float) $s->net, "Net pay - {$who}");
                }
            }
            $j = $this->posting->post(['narration' => "Payroll {$period->label}", 'source' => 'payroll', 'type' => 'PAYROLL', 'reference' => "PAY-{$period->year}-".str_pad($period->month, 2, '0', STR_PAD_LEFT), 'lines' => $lines]);
            foreach ($loanApps as [$loan, $components]) {
                app(LoanService::class)->applyRepayment($loan, $components, $j, 'payroll', $j->journal_no);
            }
            Payslip::where('salary_period_id', $period->id)->update(['status' => 'paid']);
            $period->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => staff_id(), 'journal_id' => $j->id, 'remarks' => $remarks ?? $period->remarks]);

            return $j->journal_no;
        });
    }

    /** Next employee number. */
    public static function nextEmployeeNo(): string
    {
        $last = Employee::max('id') ?? 0;

        return 'EMP'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
