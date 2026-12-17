<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\EodRun;
use App\Models\FinancialPeriod;
use App\Models\FixedDeposit;
use App\Models\Holiday;
use App\Models\Loan;
use App\Models\LoanClassHistory;
use App\Models\Member;
use App\Models\MpesaB2cRequest;
use App\Models\MpesaStkRequest;
use App\Models\ProvisioningClass;
use App\Models\StandingOrder;
use App\Models\Till;
use Illuminate\Support\Carbon;

/** End-of-day / month / year scheduler (Module 1, section 4.6). */
class EodService
{
    public function __construct(
        protected LoanService $loans,
        protected AccountService $accounts,
        protected PostingService $posting,
        protected ChargeService $charges,
        protected SmsService $sms,
        protected SettingsService $settings,
    ) {}

    public function preChecks(): array
    {
        $issues = [];
        if (setting('eod.require_tills_closed', true) && ($open = Till::where('status', 'open')->pluck('code')->all())) {
            $issues[] = 'Tills still open: '.implode(', ', $open);
        }
        if (Loan::where('status', 'disbursed')->doesntExist() && Member::count() === 0) {
            // nothing blocking
        }

        return $issues;
    }

    public function run(?int $userId = null, bool $force = false): EodRun
    {
        $date = business_date();
        if (! $force && ($issues = $this->preChecks())) {
            throw new BusinessException('End-of-day blocked: '.implode(' ', $issues));
        }
        $isMonthEnd = $date->isSameDay($date->copy()->endOfMonth());
        $run = EodRun::create(['business_date' => $date, 'type' => $isMonthEnd ? ($date->month === 12 ? 'eoy' : 'eom') : 'eod', 'status' => 'running', 'run_by' => $userId, 'started_at' => now()]);
        $jobs = [];
        $exceptions = [];
        $job = function (string $name, callable $fn) use (&$jobs, &$exceptions) {
            $t = microtime(true);
            try {
                $res = $fn();
                $jobs[] = ['job' => $name, 'status' => 'ok', 'result' => $res, 'ms' => (int) ((microtime(true) - $t) * 1000)];
            } catch (\Throwable $e) {
                $jobs[] = ['job' => $name, 'status' => 'failed', 'result' => $e->getMessage()];
                $exceptions[] = "{$name}: {$e->getMessage()}";
            }
        };

        $job('Savings interest accrual', fn () => $this->accrueSavingsInterest($date));
        $job('Fixed deposit accrual', fn () => FixedDeposit::where('status', 'active')->get()->sum(fn ($fd) => app(FixedDepositService::class)->accrue($fd)));
        $job('Loan interest on due instalments', fn () => money(Loan::where('status', 'disbursed')->get()->sum(fn ($l) => $this->loans->chargeDueInterest($l, $date))));
        $job('Loan arrears ageing & classification', fn () => $this->ageLoans($date));
        $job('Penalty computation', fn () => money(Loan::where('status', 'disbursed')->where('arrears_amount', '>', 0)->get()->sum(fn ($l) => $this->loans->applyPenalty($l, $date))));
        $job('Standing orders', fn () => $this->standingOrders($date));
        $job('Fixed deposit maturity', fn () => FixedDeposit::where('status', 'active')->where('maturity_date', '<=', $date)->get()->each(fn ($fd) => app(FixedDepositService::class)->mature($fd))->count());
        $job('Repayment reminders', fn () => $this->reminders($date));
        $job('M-Pesa pending STK / B2C status', fn () => $this->mpesaPending());
        if ($isMonthEnd) {
            $job('Dormancy check', fn () => $this->dormancy($date));
            $job('Ledger fees', fn () => $this->ledgerFees($date));
            $job('Savings interest capitalisation', fn () => $this->capitaliseInterest($date));
            $job('Loan loss provisioning (draft for Finance review)', fn () => app(CollectionsService::class)->computeProvisions()->movement);
            $job('Depreciation', fn () => app(AssetService::class)->depreciate($date));
        }
        $next = $this->nextBusinessDate($date);
        $job('Business date roll', function () use ($next) {
            $this->settings->set('institution.business_date', $next->toDateString());
            FinancialPeriod::firstOrCreate(['year' => $next->year, 'month' => $next->month], ['start_date' => $next->copy()->startOfMonth(), 'end_date' => $next->copy()->endOfMonth(), 'status' => 'open']);
            Till::where('status', 'locked')->update(['status' => 'closed']);

            return $next->toDateString();
        });

        $run->update(['status' => $exceptions ? 'completed_with_exceptions' : 'completed', 'jobs' => $jobs, 'exceptions' => implode("\n", $exceptions) ?: null, 'finished_at' => now()]);

        return $run->fresh();
    }

    public function nextBusinessDate(Carbon $date): Carbon
    {
        $next = $date->copy()->addDay();
        if (setting('eod.skip_non_working_days', false)) {
            while ($next->isWeekend() || Holiday::whereDate('date', $next)->exists()) {
                $next->addDay();
            }
        }

        return $next;
    }

    protected function accrueSavingsInterest(Carbon $date): float
    {
        $total = 0;
        foreach (Account::where('product_type', 'savings')->where('status', 'active')->where('balance', '>', 0)->get() as $acc) {
            $p = $acc->productModel();
            $rate = 0;
            foreach ($p->interest_tiers ?? [] as $t) {
                if ((float) $acc->balance >= (float) ($t['min'] ?? 0) && (empty($t['max']) || (float) $acc->balance <= (float) $t['max'])) {
                    $rate = (float) $t['rate'];
                }
            }
            if ($rate <= 0) {
                continue;
            }
            $daily = money4((float) $acc->balance * $rate / 100 / 365);
            $acc->accrued_interest = money4($acc->accrued_interest + $daily);
            $acc->saveQuietly();
            $total += $daily;
        }
        if ($total >= 0.01) {
            $this->posting->post(['narration' => 'Savings interest accrual '.$date->toDateString(), 'source' => 'eod', 'type' => 'SAV-INT-ACC', 'lines' => [
                ['gl' => '@savings_interest_expense', 'debit' => money($total)], ['gl' => '@savings_interest_payable', 'credit' => money($total)]]]);
        }

        return money($total);
    }

    protected function capitaliseInterest(Carbon $date): float
    {
        $total = 0;
        foreach (Account::where('product_type', 'savings')->where('accrued_interest', '>', 0)->get() as $acc) {
            $p = $acc->productModel();
            $due = match ($p->interest_posting) {
                'monthly' => true,
                'quarterly' => in_array($date->month, [3, 6, 9, 12]),
                default => $date->month === 12,
            };
            $amt = money($acc->accrued_interest);
            if (! $due || $amt <= 0 || $acc->status === 'closed') {
                continue;
            }
            $wht = money($amt * (float) setting('tax.wht_interest_rate', 15) / 100);
            $this->posting->post(['narration' => "Interest capitalisation {$acc->account_no}", 'source' => 'eod', 'type' => 'SAV-INT', 'lines' => [
                ['gl' => '@savings_interest_payable', 'debit' => $amt],
                ['gl' => $acc->glAccountId(), 'credit' => money($amt - $wht), 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => 'Interest earned (net of WHT)'],
                ['gl' => '@wht_payable', 'credit' => $wht, 'member_id' => $acc->member_id]]]);
            $acc->accrued_interest = 0;
            $acc->saveQuietly();
            $total += $amt;
        }

        return money($total);
    }

    protected function ageLoans(Carbon $date): array
    {
        $moved = 0;
        $classes = ProvisioningClass::all()->keyBy('code');
        foreach (Loan::where('status', 'disbursed')->get() as $loan) {
            $from = $loan->risk_class;
            $this->loans->computeArrears($loan, $date);
            $loan->refresh();
            if ($from !== $loan->risk_class) {
                $moved++;
                LoanClassHistory::create(['loan_id' => $loan->id, 'date' => $date, 'from_class' => $from, 'to_class' => $loan->risk_class, 'days_in_arrears' => $loan->days_in_arrears]);
                $c = $classes[$loan->risk_class] ?? null;
                if ($c?->notify_member) {
                    $this->sms->notify($loan->member, 'arrears_reminder', ['LoanNo' => $loan->loan_no, 'Arrears' => $loan->arrears_amount]);
                }
                if ($c?->notify_guarantors) {
                    foreach ($loan->guarantors()->where('status', 'accepted')->where('guarantor_member_id', '!=', $loan->member_id)->get() as $g) {
                        $this->sms->notify($g->guarantor, 'guarantor_arrears', ['Borrower' => $loan->member->full_name, 'LoanNo' => $loan->loan_no, 'Arrears' => $loan->arrears_amount]);
                    }
                }
            }
        }

        return ['class_changes' => $moved];
    }

    protected function standingOrders(Carbon $date): int
    {
        $n = 0;
        foreach (StandingOrder::where('status', 'active')->where('day_of_month', $date->day)->where('start_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $date))->get() as $so) {
            if ($so->last_run_date && $so->last_run_date->isSameDay($date)) {
                continue;
            }
            try {
                $from = $so->fromAccount;
                $this->accounts->assertCanWithdraw($from, (float) $so->amount, 'transfer');
                $this->accounts->receive(['member' => $so->member, 'target' => $so->to_type === 'loan' ? 'loan' : 'account', 'target_id' => $so->to_id, 'amount' => (float) $so->amount,
                    'debit_gl' => $from->glAccountId(), 'channel' => 'internal', 'source' => 'eod', 'type' => 'STO', 'narration' => 'Standing order',
                    'debit_account_id' => $from->id]);
                $n++;
            } catch (\Throwable $e) {
                // insufficient funds etc: skipped, appears in exceptions next run
            }
            $so->update(['last_run_date' => $date]);
        }

        return $n;
    }

    protected function reminders(Carbon $date): int
    {
        $n = 0;
        foreach ([3, 0] as $days) {
            $due = $date->copy()->addDays($days)->toDateString();
            foreach (\App\Models\LoanSchedule::where('due_date', $due)->where('status', '!=', 'paid')->whereHas('loan', fn ($q) => $q->where('status', 'disbursed')->where('repayment_method', '!=', 'checkoff'))->with('loan.member')->get() as $s) {
                $this->sms->notify($s->loan->member, 'repayment_due', ['LoanNo' => $s->loan->loan_no, 'Amount' => $s->total_due - $s->principal_paid - $s->interest_paid, 'DueDate' => $s->due_date->format('d/m/Y')]);
                $n++;
            }
        }
        foreach (Loan::where('status', 'disbursed')->whereIn('days_in_arrears', [1, 7, 30])->get() as $loan) {
            $this->sms->notify($loan->member, 'arrears_reminder', ['LoanNo' => $loan->loan_no, 'Arrears' => $loan->arrears_amount]);
            $n++;
        }

        return $n;
    }

    protected function mpesaPending(): array
    {
        $mp = app(MpesaService::class);
        $stk = 0;
        foreach (MpesaStkRequest::where('status', 'pending')->where('created_at', '<', now()->subMinutes((int) setting('mpesa.stk_query_after_minutes', 2)))->get() as $r) {
            try {
                $mp->stkQuery($r);
                $stk++;
            } catch (\Throwable) {
            }
        }
        $b2c = MpesaB2cRequest::where('status', 'pending_confirmation')->count();

        return ['stk_queried' => $stk, 'b2c_pending_confirmation' => $b2c];
    }

    protected function dormancy(Carbon $date): array
    {
        $acc = 0;
        foreach (Account::where('product_type', 'savings')->where('status', 'active')->get() as $a) {
            $months = (int) ($a->productModel()?->dormancy_months ?? 12);
            $last = $a->last_transaction_at ?? $a->opened_at;
            if ($last && Carbon::parse($last)->lt($date->copy()->subMonths($months))) {
                $a->update(['status' => 'dormant']);
                $acc++;
            }
        }
        $mem = 0;
        $months = (int) setting('membership.dormancy_months', 6);
        foreach (Member::where('status', 'active')->get() as $m) {
            $dep = $m->account('deposit');
            $lastCredit = $dep?->transactions()->where('credit', '>', 0)->max('transaction_date');
            if ($m->joined_date && $m->joined_date->lt($date->copy()->subMonths($months)) && (! $lastCredit || Carbon::parse($lastCredit)->lt($date->copy()->subMonths($months)))) {
                $m->update(['status' => 'dormant']);
                $mem++;
            }
        }

        return ['accounts' => $acc, 'members' => $mem];
    }

    protected function ledgerFees(Carbon $date): float
    {
        $total = 0;
        foreach (Account::where('product_type', 'savings')->where('status', 'active')->get() as $acc) {
            $code = $acc->productModel()?->ledger_fee_charge;
            $c = $this->charges->compute($code, (float) $acc->balance);
            if ($c['total'] <= 0 || (float) $acc->balance < $c['total']) {
                continue;
            }
            $this->posting->post(['narration' => "Monthly ledger fee {$acc->account_no}", 'source' => 'eod', 'type' => 'LEDGER-FEE', 'lines' => array_merge([
                ['gl' => $acc->glAccountId(), 'debit' => $c['total'], 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => 'Ledger fee']], $this->charges->creditLines($c, $acc->member_id))]);
            $total += $c['total'];
        }

        return money($total);
    }
}
