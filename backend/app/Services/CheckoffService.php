<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\CheckoffLine;
use App\Models\CheckoffSchedule;
use App\Models\Employer;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** Module 10: Check-off (payroll deduction) management. */
class CheckoffService
{
    public function __construct(protected PostingService $posting, protected AccountService $accounts, protected SmsService $sms) {}

    protected function codeFor(Employer $e, string $target): string
    {
        $codes = array_flip($e->deduction_codes ?? []);

        return (string) ($codes[$target] ?? $target);
    }

    /** Expected deductions per member and code (deposits, each loan instalment, shares build-up). */
    public function generateExpected(Employer $e, int $year, int $month): CheckoffSchedule
    {
        return DB::transaction(function () use ($e, $year, $month) {
            CheckoffSchedule::where(['employer_id' => $e->id, 'year' => $year, 'month' => $month, 'type' => 'expected'])->each(fn ($s) => $s->delete());
            $s = CheckoffSchedule::create(['employer_id' => $e->id, 'year' => $year, 'month' => $month, 'type' => 'expected', 'status' => 'draft', 'created_by' => staff_id()]);
            $total = 0;
            foreach (Member::where('employer_id', $e->id)->whereIn('status', ['active', 'dormant'])->get() as $m) {
                $dep = max((float) $m->monthly_contribution, (float) ($m->category?->min_monthly_deposit ?? 0), (float) ($m->account('deposit')?->productModel()?->min_monthly_contribution ?? 0));
                if ($dep > 0) {
                    $s->lines()->create(['payroll_no' => $m->payroll_no, 'name' => $m->full_name, 'member_id' => $m->id, 'deduction_code' => $this->codeFor($e, 'DEP'), 'target_type' => 'DEP', 'expected_amount' => $dep]);
                    $total += $dep;
                }
                $share = $m->account('share');
                if ($share) {
                    $sp = $share->productModel();
                    $short = (float) $sp->min_shares * (float) $sp->par_value - (float) $share->balance;
                    if ($short > 0 && (float) $sp->min_monthly_purchase > 0) {
                        $amt = min($short, (float) $sp->min_monthly_purchase);
                        $s->lines()->create(['payroll_no' => $m->payroll_no, 'name' => $m->full_name, 'member_id' => $m->id, 'deduction_code' => $this->codeFor($e, 'SHR'), 'target_type' => 'SHR', 'expected_amount' => $amt]);
                        $total += $amt;
                    }
                }
                foreach ($m->loans()->where('status', 'disbursed')->where('repayment_method', 'checkoff')->get() as $loan) {
                    $amt = min((float) $loan->installment_amount + (float) $loan->arrears_amount, $loan->totalOutstanding());
                    if ($amt > 0) {
                        $s->lines()->create(['payroll_no' => $m->payroll_no, 'name' => $m->full_name, 'member_id' => $m->id, 'deduction_code' => $this->codeFor($e, 'LN'), 'target_type' => 'LN', 'target_id' => $loan->id, 'expected_amount' => money($amt)]);
                        $total += $amt;
                    }
                }
            }
            $s->update(['total_amount' => money($total)]);

            return $s;
        });
    }

    /** Upload the employer's actual deduction file (rows of payroll_no, name, code, amount). */
    public function uploadActual(Employer $e, int $year, int $month, array $rows, ?float $bankAmount, ?string $bankRef): CheckoffSchedule
    {
        return DB::transaction(function () use ($e, $year, $month, $rows, $bankAmount, $bankRef) {
            $s = CheckoffSchedule::create(['employer_id' => $e->id, 'year' => $year, 'month' => $month, 'type' => 'actual', 'status' => 'uploaded',
                'bank_receipt_amount' => $bankAmount, 'bank_reference' => $bankRef, 'created_by' => staff_id()]);
            $expected = CheckoffSchedule::where(['employer_id' => $e->id, 'year' => $year, 'month' => $month, 'type' => 'expected'])->latest()->first();
            $codes = $e->deduction_codes ?? [];
            $total = 0;
            foreach ($rows as $r) {
                $payroll = trim((string) ($r['payroll_no'] ?? ''));
                $code = trim((string) ($r['code'] ?? ''));
                $amount = money($r['amount'] ?? 0);
                $total += $amount;
                $m = Member::where('employer_id', $e->id)->where('payroll_no', $payroll)->first();
                $target = $codes[$code] ?? (in_array(strtoupper($code), ['DEP', 'SHR', 'LN', 'SAV', 'REG']) ? strtoupper($code) : null);
                $exp = $expected && $m ? $expected->lines()->where('member_id', $m->id)->where('target_type', $target)->first() : null;
                $expAmt = (float) ($exp->expected_amount ?? 0);
                $status = ! $m || ! $target ? 'unmatched' : (abs($expAmt - $amount) > 0.004 && $exp ? 'variance' : 'matched');
                $s->lines()->create(['payroll_no' => $payroll, 'name' => $r['name'] ?? $m?->full_name, 'member_id' => $m?->id, 'deduction_code' => $code,
                    'target_type' => $target, 'target_id' => $exp->target_id ?? null, 'expected_amount' => $expAmt, 'actual_amount' => $amount,
                    'variance' => money($amount - $expAmt), 'status' => $status, 'variance_reason' => ! $m ? 'Payroll number not found' : (! $target ? 'Unknown deduction code' : null)]);
            }
            // Expected lines that were not deducted at all
            if ($expected) {
                foreach ($expected->lines as $el) {
                    if (! $s->lines()->where('member_id', $el->member_id)->where('target_type', $el->target_type)->exists()) {
                        $s->lines()->create(['payroll_no' => $el->payroll_no, 'name' => $el->name, 'member_id' => $el->member_id, 'deduction_code' => $el->deduction_code,
                            'target_type' => $el->target_type, 'target_id' => $el->target_id, 'expected_amount' => $el->expected_amount, 'actual_amount' => 0,
                            'variance' => -$el->expected_amount, 'status' => 'variance', 'variance_reason' => 'Not deducted']);
                    }
                }
            }
            $s->update(['total_amount' => money($total), 'status' => 'matched']);
            if ($bankAmount !== null && abs($bankAmount - $total) > 0.004) {
                $s->update(['status' => 'uploaded']);
            }

            return $s;
        });
    }

    /** Post: DR employer clearing / bank, CR each member's products by allocation priority, in one batch. */
    public function post(CheckoffSchedule $s): void
    {
        DB::transaction(function () use ($s) {
            if ($s->type !== 'actual' || $s->status === 'posted') {
                throw new BusinessException('Only un-posted actual schedules can be posted.');
            }
            $e = $s->employer;
            $debitGl = $e->clearing_gl_id ?: '@checkoff_clearing';
            $map = ['DEP' => 'deposit', 'SHR' => 'share', 'SAV' => 'savings', 'LN' => 'loan', 'REG' => 'registration'];
            foreach ($s->lines()->where('actual_amount', '>', 0)->get() as $l) {
                if (! $l->member_id || ! $l->target_type) {
                    $this->posting->post(['narration' => "Check-off unmatched {$e->code} {$l->payroll_no}", 'source' => 'checkoff', 'type' => 'CHK-SUSP', 'lines' => [
                        ['gl' => $debitGl, 'debit' => $l->actual_amount], ['gl' => '@checkoff_suspense', 'credit' => $l->actual_amount]]]);
                    $l->update(['status' => 'unmatched']);

                    continue;
                }
                $target = $map[$l->target_type] ?? 'default';
                if ($target === 'savings' && ! is_dt_sacco()) {
                    $target = 'deposit';
                }
                $this->accounts->receive(['member' => Member::find($l->member_id), 'target' => $target, 'target_id' => $target === 'loan' ? $l->target_id : null,
                    'amount' => (float) $l->actual_amount, 'debit_gl' => $debitGl, 'channel' => 'checkoff', 'source' => 'checkoff', 'type' => 'CHECKOFF',
                    'reference' => "{$e->code}-{$s->year}{$s->month}", 'narration' => "Check-off {$e->code} ".sprintf('%02d/%d', $s->month, $s->year), 'notify' => false]);
                $l->update(['status' => $l->status === 'variance' ? 'variance' : 'posted']);
            }
            $s->update(['status' => 'posted']);
            // Members with shortfalls are prompted to pay the balance via M-Pesa
            foreach ($s->lines()->where('variance', '<', 0)->whereNotNull('member_id')->get()->groupBy('member_id') as $mid => $lines) {
                $this->sms->notify(Member::find($mid), 'checkoff_shortfall', ['Amount' => abs($lines->sum('variance'))]);
            }
        });
    }

    /** Record the employer's bank remittance: DR bank, CR employer clearing (receivable). */
    public function recordRemittance(Employer $e, float $amount, int $bankGl, string $ref): void
    {
        $this->posting->post(['narration' => "Check-off remittance {$e->name} {$ref}", 'source' => 'bank', 'type' => 'CHK-REMIT', 'reference' => $ref, 'lines' => [
            ['gl' => $bankGl, 'debit' => $amount], ['gl' => $e->clearing_gl_id ?: '@checkoff_clearing', 'credit' => $amount]]]);
    }
}
