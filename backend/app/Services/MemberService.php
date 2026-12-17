<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberExit;
use Illuminate\Support\Facades\DB;

/** Module 3: Membership (registration, approval, lifecycle, exit). */
class MemberService
{
    public function __construct(
        protected NumberingService $numbers,
        protected AccountService $accounts,
        protected PostingService $posting,
        protected SmsService $sms,
        protected ApprovalService $approvals,
    ) {}

    public function duplicates(array $d, ?int $ignoreId = null): array
    {
        $q = Member::query()->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->whereNotIn('status', ['rejected', 'withdrawn'])
            ->where(function ($q) use ($d) {
                $q->where('id_number', $d['id_number'] ?? '-');
                if (! empty($d['kra_pin'])) {
                    $q->orWhere('kra_pin', $d['kra_pin']);
                }
                if (! empty($d['phone'])) {
                    $q->orWhere('phone', normalize_phone($d['phone']));
                }
            });

        return $q->get(['id', 'member_no', 'first_name', 'last_name', 'id_number', 'phone', 'kra_pin'])->all();
    }

    /** AML risk rating rules from Setup (PEP, occupation, county, source of funds). */
    public function amlRisk(array $d): string
    {
        if (! empty($d['is_pep'])) {
            return 'high';
        }
        $high = array_map('strtolower', (array) setting('membership.high_risk_occupations', []));
        $counties = array_map('strtolower', (array) setting('membership.high_risk_counties', []));
        $score = 0;
        if (in_array(strtolower($d['occupation'] ?? ''), $high)) {
            $score += 2;
        }
        if (in_array(strtolower($d['county'] ?? ''), $counties)) {
            $score += 1;
        }
        if (($d['member_type'] ?? 'individual') === 'corporate') {
            $score += 1;
        }

        return $score >= 2 ? 'high' : ($score === 1 ? 'medium' : 'low');
    }

    public function register(array $d): Member
    {
        return DB::transaction(function () use ($d) {
            $d['phone'] = normalize_phone($d['phone']);
            if ($dups = $this->duplicates($d)) {
                throw new BusinessException('Possible duplicate member: '.collect($dups)->map(fn ($m) => ($m->member_no ?? 'applicant').' '.$m->first_name.' '.$m->last_name)->join(', '));
            }
            $nominees = $d['nominees'] ?? [];
            unset($d['nominees']);
            $nom = array_filter($nominees, fn ($n) => ($n['type'] ?? 'nominee') === 'nominee');
            if ($nom) {
                $max = (int) setting('membership.max_nominees', 5);
                if (count($nom) > $max) {
                    throw new BusinessException("Maximum of {$max} nominees allowed.");
                }
                if (abs(array_sum(array_column($nom, 'percentage')) - 100) > 0.01) {
                    throw new BusinessException('Nominee percentages must total 100%.');
                }
            }
            $m = Member::create(array_merge($d, [
                'status' => 'applicant',
                'aml_risk' => $this->amlRisk($d),
                'application_date' => business_date(),
                'branch_id' => $d['branch_id'] ?? auth()->user()?->branch_id,
                'created_by' => staff_id(),
            ]));
            foreach ($nominees as $n) {
                $m->nominees()->create($n);
            }
            $this->approvals->submit('member_registration', "New member application: {$m->full_name} (ID {$m->id_number})", ['member_id_subject' => $m->id], 0, $m);

            $fee = (float) setting('membership.registration_fee', 1000);
            $this->sms->send($m->phone, "Dear {$m->first_name}, your application to ".setting('institution.short_name', 'the Sacco')." has been received. Pay registration fee KES ".number_format($fee)." via Paybill ".setting('mpesa.paybill_display')." Account {$m->id_number}.", 'application_received', $m->id);

            return $m;
        });
    }

    /** Approval: generate member number, open default accounts, move fee from suspense to income. */
    public function approve(Member $m): Member
    {
        return DB::transaction(function () use ($m) {
            $m = Member::lockForUpdate()->find($m->id);
            if ($m->status !== 'applicant') {
                throw new BusinessException('Only applicants can be approved.');
            }
            $fee = (float) setting('membership.registration_fee', 1000);
            if (setting('membership.require_fee_before_approval', true) && (float) $m->registration_fee_paid < $fee) {
                throw new BusinessException('Registration fee of KES '.number_format($fee).' not fully paid (paid KES '.number_format($m->registration_fee_paid).').');
            }
            $m->update(['member_no' => $this->numbers->next('member', $m->branch_id), 'status' => 'active', 'joined_date' => business_date()]);
            $this->accounts->openDefaultAccounts($m);

            $paid = (float) $m->registration_fee_paid;
            if ($paid > 0) {
                $feePart = min($fee, $paid);
                $this->posting->post(['narration' => "Registration fee {$m->member_no}", 'source' => 'system', 'type' => 'REG-FEE', 'lines' => [
                    ['gl' => '@registration_suspense', 'debit' => $feePart, 'member_id' => $m->id],
                    ['gl' => '@registration_income', 'credit' => $feePart, 'member_id' => $m->id],
                ]]);
                if ($paid - $fee > 0.004) { // excess held against the application goes to default allocation
                    $this->accounts->receive(['member' => $m->fresh(), 'target' => 'default', 'amount' => $paid - $fee, 'debit_gl' => '@registration_suspense',
                        'narration' => 'Excess paid with application', 'channel' => 'internal', 'notify' => false]);
                }
            }
            $m->refresh();
            $this->sms->notify($m, 'welcome', ['MemberNo' => $m->member_no]);

            return $m;
        });
    }

    /** Phone/bank/nominee changes go through maker-checker; a phone change SMSes both numbers. */
    public function applyProfileChange(Member $m, array $changes): void
    {
        $old = $m->phone;
        if (isset($changes['phone'])) {
            $changes['phone'] = normalize_phone($changes['phone']);
            $changes['phone_changed_at'] = now();
        }
        $nominees = $changes['nominees'] ?? null;
        unset($changes['nominees']);
        $m->update($changes);
        if (is_array($nominees)) {
            $m->nominees()->delete();
            foreach ($nominees as $n) {
                $m->nominees()->create($n);
            }
        }
        if (isset($changes['phone']) && $old !== $changes['phone']) {
            $msg = "Dear {$m->first_name}, the phone number on your ".setting('institution.short_name', 'Sacco')." account was changed. If you did not request this, call us immediately.";
            $this->sms->send($old, $msg, 'phone_changed', $m->id);
            $this->sms->send($changes['phone'], $msg, 'phone_changed', $m->id);
        }
    }

    // ---------------------------------------------------------------- Exit (section 6.4)

    public function giveNotice(Member $m, string $reason, string $type = 'withdrawal'): MemberExit
    {
        if (! in_array($m->status, ['active', 'dormant', 'suspended', 'deceased'])) {
            throw new BusinessException('Member is not eligible for exit.');
        }
        $days = $type === 'deceased' ? 0 : (int) setting('membership.exit_notice_days', 60);
        $exit = MemberExit::create([
            'member_id' => $m->id, 'notice_date' => business_date(), 'earliest_exit_date' => business_date()->addDays($days),
            'reason' => $reason, 'exit_type' => $type, 'status' => 'notice', 'created_by' => staff_id(),
        ]);
        $m->update(['status' => $type === 'deceased' ? 'deceased' : 'exit_in_progress']);
        $exit->update(['computation' => $this->computeExit($m)]);

        return $exit;
    }

    public function computeExit(Member $m): array
    {
        $deposits = (float) ($m->account('deposit')?->balance ?? 0);
        $savings = (float) $m->accounts()->where('product_type', 'savings')->sum('balance');
        $shares = (float) ($m->account('share')?->balance ?? 0);
        $loans = $m->loans()->where('status', 'disbursed')->get();
        $loanTotal = $loans->sum(fn (Loan $l) => $l->totalOutstanding());
        $guarantees = (float) $m->guarantees()->where('status', 'accepted')->sum(DB::raw('amount - released_amount - recovered_amount'));
        $fee = (float) setting('membership.exit_fee', 0);
        $net = money($deposits - $loanTotal - $fee);

        return [
            'deposits' => $deposits, 'savings' => $savings, 'shares' => $shares, 'loans_outstanding' => money($loanTotal),
            'active_guarantees' => money($guarantees), 'exit_fee' => $fee, 'net_refund' => $net,
            'loans' => $loans->map(fn ($l) => ['loan_no' => $l->loan_no, 'outstanding' => $l->totalOutstanding()])->all(),
            'blocking' => array_values(array_filter([
                $guarantees > 0 ? 'Member still guarantees active loans; guarantors must be substituted first.' : null,
                $net < 0 ? 'Deposits do not cover outstanding loans; balance must be paid or recovered from guarantors.' : null,
            ])),
            'share_treatment' => 'Shares are not refunded from SACCO funds: transfer to another member or hold per by-laws.',
        ];
    }

    /** Settle: offset deposits against loans, charge exit fee, move net refund to refunds payable. */
    public function settleExit(MemberExit $exit): void
    {
        DB::transaction(function () use ($exit) {
            $m = $exit->member;
            if (business_date()->lt($exit->earliest_exit_date)) {
                throw new BusinessException('Notice period not yet complete. Earliest exit date: '.$exit->earliest_exit_date->toDateString());
            }
            $c = $this->computeExit($m);
            if ($c['blocking']) {
                throw new BusinessException(implode(' ', $c['blocking']));
            }
            $dep = $m->account('deposit');
            $loanSvc = app(LoanService::class);
            foreach ($m->loans()->where('status', 'disbursed')->get() as $loan) {
                $loanSvc->chargeAccruedToDate($loan);
                $loan->refresh();
                $amt = $loan->totalOutstanding();
                [$lines, $comp] = $loanSvc->repaymentLines($loan, $amt);
                $j = $this->posting->post(['narration' => "Exit offset {$m->member_no} loan {$loan->loan_no}", 'source' => 'system', 'type' => 'EXIT-OFFSET', 'lines' => array_merge(
                    [['gl' => $dep->glAccountId(), 'debit' => $amt, 'account_id' => $dep->id, 'member_id' => $m->id, 'narration' => "Offset loan {$loan->loan_no}"]], $lines)]);
                $loanSvc->applyRepayment($loan, $comp, $j, 'offset', $m->member_no, 'offset');
            }
            $dep->refresh();
            $lines = [];
            $fee = min((float) setting('membership.exit_fee', 0), (float) $dep->balance);
            $net = money($dep->balance - $fee);
            $lines[] = ['gl' => $dep->glAccountId(), 'debit' => money($dep->balance), 'account_id' => $dep->id, 'member_id' => $m->id, 'narration' => 'Deposit refund on exit'];
            if ($fee > 0) {
                $lines[] = ['gl' => '@exit_fee_income', 'credit' => $fee, 'member_id' => $m->id, 'narration' => 'Exit fee'];
            }
            if ($net > 0) {
                $lines[] = ['gl' => '@member_refunds_payable', 'credit' => $net, 'member_id' => $m->id, 'narration' => 'Refund payable'];
            }
            $j = count($lines) > 1 || $dep->balance > 0 ? $this->posting->post(['narration' => "Member exit {$m->member_no}", 'source' => 'system', 'type' => 'EXIT', 'lines' => $lines]) : null;
            $exit->update(['status' => 'settled', 'net_refund' => $net, 'journal_id' => $j?->id, 'computation' => $c]);
            $m->update(['status' => $exit->exit_type === 'deceased' ? 'deceased' : 'withdrawn', 'exit_date' => business_date()]);
            $m->accounts()->where('product_type', 'deposit')->update(['status' => 'closed', 'closed_at' => business_date()]);

            if ($net > 0 && $exit->payout_channel === 'mpesa') {
                app(MpesaService::class)->requestB2c(['originator_type' => 'exit', 'originator_id' => $exit->id, 'member' => $m, 'amount' => $net]);
            } elseif ($net > 0 && $exit->payout_channel === 'fosa' && ($sav = $m->account('savings'))) {
                $this->posting->post(['narration' => "Exit refund to FOSA {$m->member_no}", 'source' => 'system', 'type' => 'EXIT-PAY', 'lines' => [
                    ['gl' => '@member_refunds_payable', 'debit' => $net, 'member_id' => $m->id],
                    ['gl' => $sav->glAccountId(), 'credit' => $net, 'account_id' => $sav->id, 'member_id' => $m->id],
                ]]);
            }
            $this->sms->notify($m, 'member_exit', ['Amount' => $net]);
        });
    }
}
