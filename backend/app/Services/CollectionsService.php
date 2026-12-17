<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\LoanGuarantor;
use App\Models\LoanWriteoff;
use App\Models\ProvisionRun;
use App\Models\ProvisioningClass;
use Illuminate\Support\Facades\DB;

/** Module 9: Collections, recovery and loan-loss provisioning. */
class CollectionsService
{
    public function __construct(protected PostingService $posting, protected LoanService $loans, protected SmsService $sms) {}

    /** Required provision per loan vs existing balance; the movement is posted after Finance review. */
    public function computeProvisions(): ProvisionRun
    {
        $netOfDeposits = (bool) setting('collections.provision_net_of_deposits', false);
        $classes = ProvisioningClass::orderBy('sort')->get()->keyBy('code');
        $summary = [];
        $required = 0;
        $existing = 0;
        foreach (Loan::where('status', 'disbursed')->get() as $loan) {
            $base = (float) $loan->principal_balance;
            if ($netOfDeposits) {
                $base = max(0, $base - (float) ($loan->member->account('deposit')?->balance ?? 0));
            }
            $pct = (float) ($classes[$loan->risk_class]->provision_percent ?? 0);
            $req = money($base * $pct / 100);
            $required += $req;
            $existing += (float) $loan->provision_amount;
            $s = &$summary[$loan->risk_class];
            $s = ['class' => $loan->risk_class, 'count' => ($s['count'] ?? 0) + 1, 'principal' => money(($s['principal'] ?? 0) + $loan->principal_balance),
                'percent' => $pct, 'required' => money(($s['required'] ?? 0) + $req)];
            unset($s);
        }

        return ProvisionRun::create(['run_date' => business_date(), 'required_total' => money($required), 'existing_total' => money($existing),
            'movement' => money($required - $existing), 'summary' => array_values($summary), 'status' => 'draft', 'created_by' => staff_id()]);
    }

    public function postProvisions(ProvisionRun $run): void
    {
        DB::transaction(function () use ($run) {
            if ($run->status !== 'draft') {
                throw new BusinessException('Run already posted.');
            }
            $classes = ProvisioningClass::all()->keyBy('code');
            foreach (Loan::where('status', 'disbursed')->get() as $loan) {
                $loan->update(['provision_amount' => money((float) $loan->principal_balance * (float) ($classes[$loan->risk_class]->provision_percent ?? 0) / 100)]);
            }
            $mv = (float) $run->movement;
            $j = null;
            if (abs($mv) > 0.004) {
                $j = $this->posting->post(['narration' => 'Loan loss provisioning '.$run->run_date->format('M Y'), 'source' => 'eod', 'type' => 'PROVISION', 'lines' => $mv > 0
                    ? [['gl' => '@provision_expense', 'debit' => $mv], ['gl' => '@loan_loss_provision', 'credit' => $mv]]
                    : [['gl' => '@loan_loss_provision', 'debit' => -$mv], ['gl' => '@provision_expense', 'credit' => -$mv]]]);
            }
            $run->update(['status' => 'posted', 'journal_id' => $j?->id]);
        });
    }

    public function proposeWriteoff(Loan $loan, string $resolution): LoanWriteoff
    {
        $minClass = setting('collections.writeoff_min_class', 'loss');
        $minDays = (int) setting('collections.writeoff_min_days', 360);
        if ($loan->status !== 'disbursed' || $loan->risk_class !== $minClass || $loan->days_in_arrears < $minDays) {
            throw new BusinessException("Write-off requires class '{$minClass}' and at least {$minDays} days in arrears.");
        }
        $w = LoanWriteoff::create(['loan_id' => $loan->id, 'principal' => $loan->principal_balance, 'interest' => $loan->interest_balance, 'board_resolution' => $resolution]);
        app(ApprovalService::class)->submit('loan_writeoff', "Write-off {$loan->loan_no} KES ".number_format($loan->principal_balance), ['writeoff_id' => $w->id, 'member_id' => $loan->member_id], (float) $loan->principal_balance, $w);

        return $w;
    }

    /** Write-off against the provision; suspended interest is reversed. */
    public function executeWriteoff(LoanWriteoff $w): void
    {
        DB::transaction(function () use ($w) {
            $loan = $w->loan;
            $p = $loan->product;
            $lines = [['gl' => '@loan_loss_provision', 'debit' => $loan->principal_balance, 'loan_id' => $loan->id],
                ['gl' => $p->principal_gl_id, 'credit' => $loan->principal_balance, 'loan_id' => $loan->id, 'member_id' => $loan->member_id]];
            if ((float) $loan->interest_balance > 0) {
                $susp = min((float) $loan->interest_in_suspense, (float) $loan->interest_balance);
                $lines[] = ['gl' => '@interest_suspense', 'debit' => $susp, 'loan_id' => $loan->id];
                if ($loan->interest_balance - $susp > 0) {
                    $lines[] = ['gl' => '@provision_expense', 'debit' => money($loan->interest_balance - $susp), 'loan_id' => $loan->id];
                }
                $lines[] = ['gl' => $p->interest_receivable_gl_id, 'credit' => $loan->interest_balance, 'loan_id' => $loan->id];
            }
            $j = $this->posting->post(['narration' => "Write-off loan {$loan->loan_no} ({$w->board_resolution})", 'source' => 'system', 'type' => 'WRITEOFF', 'lines' => $lines]);
            \App\Models\LoanTransaction::create(['loan_id' => $loan->id, 'journal_id' => $j->id, 'transaction_date' => business_date(), 'type' => 'writeoff', 'description' => 'Loan written off',
                'amount' => $loan->principal_balance + $loan->interest_balance, 'principal' => $loan->principal_balance, 'interest' => $loan->interest_balance, 'balance_after' => 0]);
            $loan->update(['status' => 'written_off', 'principal_balance' => 0, 'interest_balance' => 0, 'interest_in_suspense' => 0, 'provision_amount' => 0]);
            $w->update(['status' => 'posted', 'journal_id' => $j->id]);
        });
    }

    /** Recovery from guarantors' deposits in proportion to their pledges (after notice period). */
    public function guarantorRecoveryPlan(Loan $loan): array
    {
        $outstanding = $loan->totalOutstanding();
        $gs = $loan->guarantors()->where('status', 'accepted')->with('guarantor')->get();
        $pledged = $gs->sum(fn ($g) => (float) $g->amount - (float) $g->released_amount - (float) $g->recovered_amount);
        $plan = [];
        foreach ($gs as $g) {
            $locked = (float) $g->amount - (float) $g->released_amount - (float) $g->recovered_amount;
            $share = $pledged > 0 ? money(min($locked, $outstanding * $locked / $pledged)) : 0;
            $plan[] = ['guarantor_id' => $g->id, 'member_no' => $g->guarantor->member_no, 'name' => $g->guarantor->full_name, 'pledged' => $locked, 'share' => $share];
        }

        return ['loan_no' => $loan->loan_no, 'outstanding' => $outstanding, 'total_pledged' => money($pledged), 'plan' => $plan,
            'notice_days' => (int) setting('collections.guarantor_notice_days', 30)];
    }

    public function recoverFromGuarantors(Loan $loan): void
    {
        DB::transaction(function () use ($loan) {
            $plan = $this->guarantorRecoveryPlan($loan);
            foreach ($plan['plan'] as $row) {
                if ($row['share'] <= 0) {
                    continue;
                }
                $g = LoanGuarantor::find($row['guarantor_id']);
                $dep = $g->guarantor->account('deposit');
                $loan->refresh();
                [$lines, $comp] = $this->loans->repaymentLines($loan, $row['share']);
                $dep->pledged_amount = max(0, money($dep->pledged_amount - $row['share']));
                $dep->saveQuietly();
                $j = $this->posting->post(['narration' => "Guarantor recovery {$g->guarantor->member_no} for {$loan->loan_no}", 'source' => 'system', 'type' => 'GUAR-OFFSET', 'lines' => array_merge(
                    [['gl' => $dep->glAccountId(), 'debit' => $row['share'], 'account_id' => $dep->id, 'member_id' => $g->guarantor_member_id, 'narration' => "Recovery for loan {$loan->loan_no}"]], $lines)]);
                $this->loans->applyRepayment($loan, $comp, $j, 'guarantor', $g->guarantor->member_no, 'guarantor_offset');
                $g->update(['recovered_amount' => money($g->recovered_amount + $row['share']), 'status' => 'recovered']);
                $this->sms->notify($g->guarantor, 'guarantor_recovery', ['Amount' => $row['share'], 'LoanNo' => $loan->loan_no, 'Borrower' => $loan->member->full_name]);
            }
        });
    }

    /** Offset a defaulted loan from the borrower's own deposits (where by-laws permit). */
    public function offsetFromDeposits(Loan $loan, float $amount): void
    {
        DB::transaction(function () use ($loan, $amount) {
            $dep = $loan->member->account('deposit');
            $free = max(0, (float) $dep->balance - (float) $dep->pledged_amount);
            $amount = min($amount, $free, $loan->totalOutstanding());
            if ($amount <= 0) {
                throw new BusinessException('No free deposits to offset.');
            }
            [$lines, $comp] = $this->loans->repaymentLines($loan, $amount);
            $j = $this->posting->post(['narration' => "Deposit offset {$loan->loan_no}", 'source' => 'system', 'type' => 'DEP-OFFSET', 'lines' => array_merge(
                [['gl' => $dep->glAccountId(), 'debit' => $amount, 'account_id' => $dep->id, 'member_id' => $loan->member_id]], $lines)]);
            $this->loans->applyRepayment($loan, $comp, $j, 'offset', null, 'offset');
        });
    }
}
