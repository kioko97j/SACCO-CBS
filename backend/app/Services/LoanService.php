<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\GuarantorSetting;
use App\Models\Journal;
use App\Models\Loan;
use App\Models\LoanGuarantor;
use App\Models\LoanProduct;
use App\Models\LoanSchedule;
use App\Models\LoanTransaction;
use App\Models\Member;
use App\Models\ProvisioningClass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Module 8: Loans management (application -> appraisal -> approval -> disbursement -> repayment -> closure). */
class LoanService
{
    public function __construct(
        protected PostingService $posting,
        protected NumberingService $numbers,
        protected ChargeService $charges,
        protected SmsService $sms,
        protected AccountService $accounts,
        protected ApprovalService $approvals,
    ) {}

    // ------------------------------------------------------------------ Eligibility

    public function eligibility(Member $m, LoanProduct $p, ?int $excludeLoanId = null): array
    {
        $checks = [];
        $add = function ($name, $ok, $detail) use (&$checks) {
            $checks[] = ['check' => $name, 'passed' => (bool) $ok, 'detail' => $detail];
        };
        $date = business_date();

        $add('Member is active', $m->status === 'active', $m->status);
        $months = $m->joined_date ? $m->joined_date->diffInMonths($date) : 0;
        $add('Membership period', $months >= $p->min_membership_months, (int) $months." months (min {$p->min_membership_months})");

        $share = $m->account('share');
        if ($p->require_full_shares && $share) {
            $sp = $share->productModel();
            $min = (float) $sp->min_shares * (float) $sp->par_value;
            $add('Minimum share capital', (float) $share->balance >= $min, 'KES '.number_format($share->balance).' of '.number_format($min));
        }
        $dep = $m->account('deposit');
        $firstDep = $dep?->transactions()->where('credit', '>', 0)->min('transaction_date');
        $depAge = $firstDep ? Carbon::parse($firstDep)->diffInMonths($date) : 0;
        if ($p->min_deposit_age_months) {
            $add('Deposit age', $depAge >= $p->min_deposit_age_months, (int) $depAge." months (min {$p->min_deposit_age_months})");
        }
        $running = $m->loans()->whereIn('status', ['disbursed'])->when($excludeLoanId, fn ($q) => $q->where('id', '!=', $excludeLoanId))->get();
        $add('Running loans', $running->count() < $p->max_running_loans, $running->count()." of max {$p->max_running_loans}");
        if ($p->block_if_arrears) {
            $add('No loans in arrears', $running->where('arrears_amount', '>', 0)->isEmpty(), 'KES '.number_format($running->sum('arrears_amount')).' arrears');
        }
        if ($p->max_age_years && $m->date_of_birth) {
            $add('Age limit', $m->date_of_birth->age <= $p->max_age_years, $m->date_of_birth->age.' years');
        }
        if ($p->eligible_categories && $m->category_id) {
            $add('Member category', in_array($m->category_id, $p->eligible_categories), 'category '.$m->category_id);
        }

        $deposits = (float) ($dep?->balance ?? 0);
        $pledged = (float) ($dep?->pledged_amount ?? 0);
        $outstanding = (float) $running->sum('principal_balance');
        if ($p->product_kind === 'instant_mobile') {
            $score = $this->creditScore($m);
            $limit = $score >= (int) ($p->min_score ?? 0) ? max(0, ($deposits - $pledged) * (float) ($p->score_limit_percent ?? 50) / 100) : 0;
            $add('Credit score', $score >= (int) ($p->min_score ?? 0), "score {$score}");
            $max = min($limit, (float) $p->max_amount);
        } elseif ((float) $p->deposit_multiplier > 0) {
            $max = min((float) $p->max_amount, $deposits * (float) $p->deposit_multiplier - $outstanding - $pledged);
        } else {
            $max = (float) $p->max_amount; // salary / collateral based: limited by appraisal
        }
        $max = max(0, money($max));
        $add('Within product minimum', $max >= (float) $p->min_amount, 'max eligible KES '.number_format($max));

        return [
            'eligible' => collect($checks)->every('passed'),
            'max_amount' => $max,
            'deposits' => $deposits,
            'free_deposits' => max(0, $deposits - $pledged),
            'pledged' => $pledged,
            'outstanding_loans' => $outstanding,
            'multiplier' => (float) $p->deposit_multiplier,
            'checks' => $checks,
        ];
    }

    /** Simple scoring model for instant mobile loans (setup thresholds on the product). */
    public function creditScore(Member $m): int
    {
        $score = 300;
        $dep = (float) ($m->account('deposit')?->balance ?? 0);
        $score += min(200, (int) ($dep / 1000));
        $months = $m->joined_date ? $m->joined_date->diffInMonths(business_date()) : 0;
        $score += min(100, (int) $months * 5);
        $closed = $m->loans()->where('status', 'closed')->count();
        $score += min(150, $closed * 30);
        $maxDia = (int) $m->loans()->whereIn('status', ['disbursed', 'written_off'])->max('days_in_arrears');
        $score -= min(300, $maxDia * 3);
        if ($m->loans()->where('status', 'written_off')->exists()) {
            $score -= 300;
        }

        return max(0, min(900, $score));
    }

    // ------------------------------------------------------------------ Schedule

    public function monthlyRate(float $rate, string $basis = 'annual'): float
    {
        return $basis === 'monthly' ? $rate / 100 : $rate / 100 / 12;
    }

    /** Repayment schedule for reducing balance, amortised (annuity) or flat methods. */
    public function schedule(float $amount, float $rate, int $months, string $method, Carbon $start, int $grace = 0, string $basis = 'annual', ?int $dueDay = null): array
    {
        $r = $this->monthlyRate($rate, $basis);
        $rows = [];
        $bal = $amount;
        $inst = $method === 'amortised' && $r > 0 ? $amount * $r / (1 - pow(1 + $r, -$months)) : null;
        $first = $start->copy()->addMonthsNoOverflow(1 + $grace);
        if ($dueDay) {
            $first->day(min($dueDay, $first->daysInMonth));
        }
        for ($i = 1; $i <= $months; $i++) {
            $due = $first->copy()->addMonthsNoOverflow($i - 1);
            if ($dueDay) {
                $due->day(min($dueDay, $due->daysInMonth));
            }
            $interest = match ($method) {
                'flat' => $amount * $r,
                default => $bal * $r,
            };
            $principal = match ($method) {
                'amortised' => $inst ? $inst - $interest : $amount / $months,
                default => $amount / $months,
            };
            if ($i === $months) {
                $principal = $bal;
            }
            $principal = money($principal);
            $interest = money($interest);
            $rows[] = [
                'installment_no' => $i, 'due_date' => $due->toDateString(), 'opening_balance' => money($bal),
                'principal_due' => $principal, 'interest_due' => $interest, 'total_due' => money($principal + $interest),
            ];
            $bal = money($bal - $principal);
        }

        return $rows;
    }

    public function scheduleSummary(array $rows, float $charges = 0): array
    {
        $interest = array_sum(array_column($rows, 'interest_due'));

        return [
            'installment' => $rows[0]['total_due'] ?? 0,
            'total_interest' => money($interest),
            'total_repayable' => money(array_sum(array_column($rows, 'total_due'))),
            'total_cost_of_credit' => money($interest + $charges),
        ];
    }

    // ------------------------------------------------------------------ Application

    public function apply(Member $m, LoanProduct $p, array $d): Loan
    {
        return DB::transaction(function () use ($m, $p, $d) {
            $amount = money($d['amount']);
            $period = (int) $d['period_months'];
            if ($amount < $p->min_amount || $amount > $p->max_amount) {
                throw new BusinessException('Amount must be between '.number_format($p->min_amount).' and '.number_format($p->max_amount));
            }
            if ($period < $p->min_period || $period > $p->max_period) {
                throw new BusinessException("Period must be between {$p->min_period} and {$p->max_period} months.");
            }
            if (! $p->is_active) {
                throw new BusinessException('Loan product is not active.');
            }
            $topup = null;
            if (! empty($d['topup_of_loan_id'])) {
                $topup = Loan::where('member_id', $m->id)->where('status', 'disbursed')->findOrFail($d['topup_of_loan_id']);
                $tp = $topup->product;
                if (! $tp->allow_topup) {
                    throw new BusinessException('Top-up is not allowed on this loan product.');
                }
                $repaidPct = $topup->amount_approved > 0 ? (1 - $topup->principal_balance / $topup->amount_approved) * 100 : 0;
                if ($repaidPct < (float) $tp->topup_min_repaid_percent) {
                    throw new BusinessException("At least {$tp->topup_min_repaid_percent}% of the existing loan must be repaid before top-up (".round($repaidPct, 1).'% repaid).');
                }
            }
            $elig = $this->eligibility($m, $p, $topup?->id);
            $failed = collect($elig['checks'])->where('passed', false)->reject(fn ($c) => $c['check'] === 'Within product minimum');
            if ($failed->isNotEmpty() && ! ($d['override'] ?? false)) {
                throw new BusinessException('Not eligible: '.$failed->map(fn ($c) => "{$c['check']} ({$c['detail']})")->join('; '));
            }
            if ($amount > $elig['max_amount'] + ($topup ? (float) $topup->principal_balance : 0) && ! ($d['override'] ?? false)) {
                throw new BusinessException('Amount exceeds maximum eligibility of KES '.number_format($elig['max_amount'], 2));
            }
            $sched = $this->schedule($amount, (float) $p->interest_rate, $period, $p->interest_method, business_date(), $p->grace_period, $p->rate_basis, $p->due_day);

            $loan = Loan::create([
                'loan_no' => $this->numbers->next('loan', $m->branch_id),
                'member_id' => $m->id,
                'loan_product_id' => $p->id,
                'channel' => $d['channel'] ?? 'branch',
                'purpose' => $d['purpose'] ?? null,
                'amount_applied' => $amount,
                'period_months' => $period,
                'interest_rate' => $p->interest_rate,
                'interest_method' => $p->interest_method,
                'repayment_method' => $d['repayment_method'] ?? ($m->employer_id ? 'checkoff' : 'mpesa'),
                'installment_amount' => $sched[0]['total_due'] ?? 0,
                'max_eligible' => $elig['max_amount'],
                'status' => 'applied',
                'is_insider' => $m->isInsider(),
                'topup_of_loan_id' => $topup?->id,
                'disbursement_channel' => $d['disbursement_channel'] ?? null,
                'application_date' => business_date(),
                'officer_id' => auth()->user() instanceof \App\Models\User ? staff_id() : null,
                'branch_id' => $m->branch_id,
                'created_by' => auth()->user() instanceof \App\Models\User ? staff_id() : null,
            ]);

            foreach ($d['guarantors'] ?? [] as $g) {
                $this->addGuarantor($loan, (int) $g['member_id'], (float) $g['amount']);
            }

            $this->sms->notify($m, 'loan_applied', ['LoanNo' => $loan->loan_no, 'Amount' => $amount, 'Product' => $p->name]);

            // Instant mobile loans: scored, auto-approved and disbursed to M-Pesa within limits
            if ($p->product_kind === 'instant_mobile' && $elig['eligible'] && $amount <= $elig['max_amount']) {
                $loan->update(['status' => 'approved', 'amount_recommended' => $amount, 'amount_approved' => $amount, 'approval_date' => business_date(), 'disbursement_channel' => 'mpesa']);
                $this->disburse($loan->fresh(), 'mpesa');
            }

            return $loan->fresh();
        });
    }

    // ------------------------------------------------------------------ Guarantors (section 11.6)

    public function guarantorSettings(): GuarantorSetting
    {
        return GuarantorSetting::first() ?? new GuarantorSetting(['max_exposure_rule' => 'free_deposits', 'exposure_multiple' => 1, 'min_guarantee' => 0, 'max_guarantees' => 10, 'release_rule' => 'proportional']);
    }

    public function addGuarantor(Loan $loan, int $guarantorId, float $amount): LoanGuarantor
    {
        $gs = $this->guarantorSettings();
        $g = Member::findOrFail($guarantorId);
        if ($g->status !== 'active') {
            throw new BusinessException("Guarantor {$g->member_no} is not an active member.");
        }
        if ($guarantorId === $loan->member_id && ! $loan->product->self_guarantee) {
            throw new BusinessException('Self-guarantee is not allowed on this product.');
        }
        if ($amount < (float) $gs->min_guarantee) {
            throw new BusinessException('Minimum guarantee is KES '.number_format($gs->min_guarantee));
        }
        $active = LoanGuarantor::where('guarantor_member_id', $guarantorId)->whereIn('status', ['pending', 'accepted'])
            ->whereHas('loan', fn ($q) => $q->whereNotIn('status', ['closed', 'rejected', 'cancelled']))->count();
        if ($active >= $gs->max_guarantees) {
            throw new BusinessException("{$g->full_name} already guarantees the maximum of {$gs->max_guarantees} loans.");
        }
        $free = $this->accounts->freeDeposits($g) * ($gs->max_exposure_rule === 'multiple' ? (float) $gs->exposure_multiple : 1);
        if ($amount > $free + 0.004) {
            throw new BusinessException("{$g->full_name} can only guarantee up to KES ".number_format($free, 2).' (free deposits).');
        }
        $lg = LoanGuarantor::create(['loan_id' => $loan->id, 'guarantor_member_id' => $guarantorId, 'amount' => $amount, 'status' => 'pending']);
        if ($guarantorId === $loan->member_id) {
            $this->respondGuarantee($lg, true, 'self');
        } else {
            $this->sms->notify($g, 'guarantor_request', ['Borrower' => $loan->member->full_name, 'Amount' => $amount, 'LoanNo' => $loan->loan_no]);
        }

        return $lg;
    }

    public function respondGuarantee(LoanGuarantor $lg, bool $accept, string $channel = 'branch'): LoanGuarantor
    {
        return DB::transaction(function () use ($lg, $accept, $channel) {
            if ($lg->status !== 'pending') {
                throw new BusinessException('This guarantee request has already been answered.');
            }
            if ($accept) {
                $dep = Account::lockForUpdate()->find($lg->guarantor->account('deposit')?->id);
                if (! $dep || $dep->balance - $dep->pledged_amount < $lg->amount - 0.004) {
                    throw new BusinessException('Insufficient free deposits to accept this guarantee.');
                }
                $dep->increment('pledged_amount', $lg->amount); // lock the pledge; guarantor's own eligibility drops
            }
            $lg->update(['status' => $accept ? 'accepted' : 'declined', 'response_channel' => $channel, 'responded_at' => now()]);
            $this->sms->notify($lg->loan->member, $accept ? 'guarantor_accepted' : 'guarantor_declined', ['Guarantor' => $lg->guarantor->full_name, 'Amount' => $lg->amount, 'LoanNo' => $lg->loan->loan_no]);

            return $lg;
        });
    }

    public function releaseGuarantors(Loan $loan, bool $all = false): void
    {
        $gs = $this->guarantorSettings();
        $principal = max(0.01, (float) ($loan->amount_approved ?: $loan->amount_applied));
        foreach ($loan->guarantors()->where('status', 'accepted')->get() as $g) {
            $locked = (float) $g->amount - (float) $g->released_amount - (float) $g->recovered_amount;
            if ($locked <= 0) {
                continue;
            }
            if ($all || $loan->principal_balance <= 0) {
                $release = $locked;
            } elseif ($gs->release_rule === 'proportional') {
                $should = (float) $g->amount * (float) $loan->principal_balance / $principal;
                $release = max(0, $locked - $should);
            } else {
                $release = 0;
            }
            $release = money($release);
            if ($release <= 0) {
                continue;
            }
            $dep = $g->guarantor->account('deposit');
            if ($dep) {
                $dep->pledged_amount = max(0, money($dep->pledged_amount - $release));
                $dep->saveQuietly();
            }
            $g->released_amount = money($g->released_amount + $release);
            if ($g->released_amount + $g->recovered_amount >= $g->amount - 0.004) {
                $g->status = 'released';
            }
            $g->save();
        }
    }

    // ------------------------------------------------------------------ Appraisal (section 11.4)

    public function appraise(Loan $loan, array $d): Loan
    {
        if (! in_array($loan->status, ['applied', 'appraised'])) {
            throw new BusinessException('Only new applications can be appraised.');
        }
        $p = $loan->product;
        $m = $loan->member;
        $amount = money($d['amount_recommended'] ?? $loan->amount_applied);
        $period = (int) ($d['period_months'] ?? $loan->period_months);
        if ($amount > (float) $p->max_amount || $period > $p->max_period || $period < $p->min_period) {
            throw new BusinessException('Recommended amount/period is outside product limits.');
        }
        $sched = $this->schedule($amount, (float) $loan->interest_rate, $period, $loan->interest_method, business_date(), $p->grace_period, $p->rate_basis, $p->due_day);
        $inst = $sched[0]['total_due'] ?? 0;

        $elig = $this->eligibility($m, $p, $loan->topup_of_loan_id);
        $guaranteed = (float) $loan->guarantors()->where('status', 'accepted')->where('guarantor_member_id', '!=', $m->id)->sum('amount');
        $selfPledge = (float) $loan->guarantors()->where('status', 'accepted')->where('guarantor_member_id', $m->id)->sum('amount');
        $ownFree = $selfPledge > 0 ? $selfPledge : $elig['free_deposits'];
        $collateral = (float) $loan->collaterals()->sum('forced_sale_value');
        $cover = $ownFree + $guaranteed + $collateral;
        $accepted = $loan->guarantors()->where('status', 'accepted')->where('guarantor_member_id', '!=', $m->id)->count();

        $gross = (float) ($d['gross_pay'] ?? $m->gross_salary ?? 0);
        $net = (float) ($d['net_pay'] ?? $m->net_salary ?? 0);
        $basic = (float) ($d['basic_pay'] ?? $gross);
        $netAfter = $net - $inst;
        $ratio = (float) ($p->affordability_ratio ?? 0);
        $affordable = $ratio <= 0 || $gross <= 0 ? null : $netAfter >= $basic * $ratio;

        $appraisal = [
            'eligibility' => $elig,
            'security' => [
                'own_free_deposits' => money($ownFree), 'guarantees' => money($guaranteed), 'collateral' => money($collateral),
                'total_cover' => money($cover), 'covered' => $cover >= $amount - 0.004 || ! $p->requires_guarantors,
                'guarantors_accepted' => $accepted, 'min_guarantors' => $p->requires_guarantors ? $p->min_guarantors : 0,
            ],
            'affordability' => [
                'gross_pay' => $gross, 'basic_pay' => $basic, 'net_pay' => $net, 'existing_deductions' => (float) ($d['existing_deductions'] ?? 0),
                'proposed_installment' => $inst, 'net_after_loan' => money($netAfter), 'ratio' => $ratio, 'one_third_rule_passed' => $affordable,
            ],
            'crb' => ['score' => $d['crb_score'] ?? null, 'listing' => $d['crb_listing'] ?? null],
            'schedule_summary' => $this->scheduleSummary($sched),
            'appraised_by' => auth()->user()?->name, 'appraised_at' => now()->toDateTimeString(),
        ];
        $loan->update([
            'amount_recommended' => $amount, 'period_months' => $period, 'installment_amount' => $inst,
            'appraisal' => $appraisal, 'officer_comments' => $d['comments'] ?? null, 'status' => 'appraised',
        ]);

        return $loan->fresh();
    }

    public function submitForApproval(Loan $loan): void
    {
        if ($loan->status !== 'appraised') {
            throw new BusinessException('Loan must be appraised before submission for approval.');
        }
        $a = $loan->appraisal;
        $p = $loan->product;
        if ($p->requires_guarantors && ! ($a['security']['covered'] ?? false)) {
            throw new BusinessException('Security cover (free deposits + guarantees + collateral) does not cover the loan amount.');
        }
        if ($p->requires_guarantors && ($a['security']['guarantors_accepted'] ?? 0) < $p->min_guarantors && ! ($a['security']['own_free_deposits'] >= $loan->amount_recommended)) {
            throw new BusinessException("At least {$p->min_guarantors} accepted guarantors are required.");
        }
        $this->approvals->submit($p->approval_workflow ?: 'loan_approval', "Loan {$loan->loan_no} - {$loan->member->full_name} - {$p->name}",
            ['loan_id' => $loan->id, 'member_id' => $loan->member_id], (float) $loan->amount_recommended, $loan, $loan->is_insider);
        $loan->update(['status' => 'pending_approval']);
    }

    public function onApproved(Loan $loan, ?string $minuteRef = null): void
    {
        $loan->update(['status' => 'approved', 'amount_approved' => $loan->amount_recommended ?? $loan->amount_applied, 'approval_date' => business_date(), 'committee_minute_ref' => $minuteRef]);
        $this->sms->notify($loan->member, 'loan_approved', ['LoanNo' => $loan->loan_no, 'Amount' => $loan->amount_approved]);
    }

    public function onRejected(Loan $loan, string $reason): void
    {
        $loan->update(['status' => 'rejected', 'officer_comments' => trim(($loan->officer_comments ?? '')."\nRejected: {$reason}")]);
        $this->releaseGuarantors($loan, true);
        $this->sms->notify($loan->member, 'loan_rejected', ['LoanNo' => $loan->loan_no, 'Reason' => $reason]);
    }

    // ------------------------------------------------------------------ Disbursement (section 11.5)

    /** Upfront charges, insurance and top-up clearance for a loan amount. */
    public function disbursementBreakdown(Loan $loan): array
    {
        $p = $loan->product;
        $amount = (float) $loan->amount_approved;
        $items = [];
        foreach ($p->charge_codes ?? [] as $code) {
            $c = $this->charges->compute($code, $amount);
            if ($c['total'] > 0) {
                $items[] = ['code' => $code, 'name' => $c['charge']->name, 'computed' => $c, 'amount' => $c['total']];
            }
        }
        $insurance = money($amount * (float) $p->insurance_rate / 100);
        $topup = 0;
        if ($loan->topup_of_loan_id) {
            $topup = $this->settlement(Loan::find($loan->topup_of_loan_id))['total'];
            if ($p->topup_charge_code) {
                $c = $this->charges->compute($p->topup_charge_code, $amount);
                if ($c['total'] > 0) {
                    $items[] = ['code' => $p->topup_charge_code, 'name' => $c['charge']->name, 'computed' => $c, 'amount' => $c['total']];
                }
            }
        }
        $chargeTotal = money(array_sum(array_column($items, 'amount')) + $insurance);
        $capitalised = $p->charges_mode === 'capitalised';
        $net = money($amount - ($capitalised ? 0 : $chargeTotal) - $topup);
        if ($net < 0) {
            throw new BusinessException('Net disbursement is negative: charges and top-up clearance exceed the loan amount.');
        }

        return ['amount' => $amount, 'charges' => $items, 'insurance' => $insurance, 'charges_total' => $chargeTotal, 'capitalised' => $capitalised,
            'topup_clearance' => $topup, 'net' => $net, 'principal' => $capitalised ? money($amount + $chargeTotal) : $amount];
    }

    public function disburse(Loan $loan, string $channel, array $details = []): Loan
    {
        if (! in_array($loan->status, ['approved', 'offer_accepted'])) {
            throw new BusinessException('Only approved loans can be disbursed.');
        }
        $allowed = $loan->product->disbursement_channels ?? ['fosa', 'mpesa', 'bank', 'third_party'];
        if (! in_array($channel, $allowed)) {
            throw new BusinessException("Disbursement via {$channel} is not allowed for this product.");
        }
        $b = $this->disbursementBreakdown($loan);
        $loan->update(['disbursement_channel' => $channel, 'disbursement_details' => $details['details'] ?? null]);

        if ($channel === 'mpesa') {
            // B2C first; loan is posted when Safaricom confirms success (section 14.9)
            $threshold = (float) setting('mpesa.b2c_approval_threshold', 300000);
            app(MpesaService::class)->requestB2c([
                'originator_type' => 'loan_disbursement', 'originator_id' => $loan->id, 'member' => $loan->member,
                'amount' => $b['net'], 'remarks' => "Loan {$loan->loan_no}",
                'needs_approval' => $b['net'] > $threshold,
            ]);
            $loan->update(['status' => 'offer_accepted']);

            return $loan->fresh();
        }

        $creditGl = match ($channel) {
            'fosa' => null,
            'bank', 'third_party' => (int) ($details['bank_gl_id'] ?? setting('gl.default_bank')),
        };

        return $this->completeDisbursement($loan, $channel, $creditGl, $details['reference'] ?? null);
    }

    public function completeDisbursement(Loan $loan, string $channel, ?int $creditGl, ?string $reference = null): Loan
    {
        return DB::transaction(function () use ($loan, $channel, $creditGl, $reference) {
            $loan = Loan::lockForUpdate()->find($loan->id);
            if ($loan->status === 'disbursed') {
                return $loan;
            }
            $p = $loan->product;
            $b = $this->disbursementBreakdown($loan);
            $m = $loan->member;
            $lines = [['gl' => $p->principal_gl_id, 'debit' => $b['principal'], 'loan_id' => $loan->id, 'member_id' => $m->id, 'narration' => "Loan {$loan->loan_no} disbursement"]];
            foreach ($b['charges'] as $c) {
                $lines = array_merge($lines, $this->charges->creditLines($c['computed'], $m->id));
            }
            if ($b['insurance'] > 0) {
                $lines[] = ['gl' => $p->insurance_payable_gl_id ?? '@insurance_payable', 'credit' => $b['insurance'], 'member_id' => $m->id, 'narration' => 'Loan protection insurance'];
            }
            $topLoan = null;
            $topComponents = null;
            if ($loan->topup_of_loan_id && $b['topup_clearance'] > 0) {
                $topLoan = Loan::find($loan->topup_of_loan_id);
                $this->chargeAccruedToDate($topLoan);
                [$tl, $topComponents] = $this->repaymentLines($topLoan->fresh(), $b['topup_clearance']);
                $lines = array_merge($lines, $tl);
            }
            if ($channel === 'fosa') {
                $sav = $m->account('savings') ?? throw new BusinessException('Member has no FOSA savings account for disbursement.');
                $lines[] = ['gl' => $sav->glAccountId(), 'credit' => $b['net'], 'account_id' => $sav->id, 'member_id' => $m->id, 'narration' => "Loan {$loan->loan_no} disbursement"];
            } elseif ($b['net'] > 0) {
                $lines[] = ['gl' => $creditGl, 'credit' => $b['net'], 'member_id' => $m->id, 'narration' => "Loan {$loan->loan_no} disbursement ({$channel})"];
            }

            $j = $this->posting->post(['narration' => "Disbursement of loan {$loan->loan_no} to {$m->full_name}", 'source' => 'loan', 'type' => 'LN-DISB', 'channel' => $channel, 'reference' => $reference ?? $loan->loan_no, 'branch_id' => $loan->branch_id, 'lines' => $lines]);
            if ($topLoan) {
                $this->applyRepayment($topLoan, $topComponents, $j, 'topup', $loan->loan_no, 'topup_clear');
            }

            $date = business_date();
            $sched = $this->schedule($b['principal'], (float) $loan->interest_rate, $loan->period_months, $loan->interest_method, $date, $p->grace_period, $p->rate_basis, $p->due_day);
            $loan->schedules()->delete();
            foreach ($sched as $row) {
                $loan->schedules()->create($row);
            }
            $loan->update([
                'status' => 'disbursed', 'disbursement_date' => $date, 'principal_balance' => $b['principal'],
                'charges_deducted' => $b['charges_total'], 'net_disbursed' => $b['net'], 'topup_cleared_amount' => $b['topup_clearance'],
                'first_due_date' => $sched[0]['due_date'], 'maturity_date' => end($sched)['due_date'], 'installment_amount' => $sched[0]['total_due'],
            ]);
            LoanTransaction::create(['loan_id' => $loan->id, 'journal_id' => $j->id, 'transaction_date' => $date, 'type' => 'disbursement',
                'description' => "Disbursement via {$channel}", 'amount' => $b['principal'], 'principal' => $b['principal'], 'balance_after' => $b['principal'], 'channel' => $channel, 'reference' => $reference]);

            $this->sms->notify($m, 'loan_disbursed', ['Product' => $p->name, 'Amount' => $b['net'], 'LoanNo' => $loan->loan_no, 'Channel' => strtoupper($channel),
                'Instalment' => $sched[0]['total_due'], 'DueDate' => Carbon::parse($sched[0]['due_date'])->format('d/m/Y')]);

            return $loan->fresh();
        });
    }

    // ------------------------------------------------------------------ Repayment (section 11.7)

    /**
     * Split an amount across penalty, insurance, interest and principal per the product's allocation order.
     * @return array{0: array, 1: array, 2: float} [credit lines, components, unallocated remainder]
     */
    public function repaymentLines(Loan $loan, float $amount): array
    {
        $p = $loan->product;
        $order = $p->allocation_order ?: ['penalty', 'insurance', 'interest', 'principal'];
        $bal = ['penalty' => (float) $loan->penalty_balance, 'insurance' => (float) $loan->insurance_balance, 'interest' => (float) $loan->interest_balance, 'principal' => (float) $loan->principal_balance];
        $c = ['penalty' => 0, 'insurance' => 0, 'interest' => 0, 'principal' => 0];
        $rest = $amount;
        foreach ($order as $k) {
            $x = money(min($rest, $bal[$k] ?? 0));
            $c[$k] = $x;
            $rest = money($rest - $x);
        }
        $lines = [];
        $mid = $loan->member_id;
        if ($c['penalty'] > 0) {
            $lines[] = ['gl' => $p->penalty_income_gl_id, 'credit' => $c['penalty'], 'loan_id' => $loan->id, 'member_id' => $mid, 'narration' => "Penalty {$loan->loan_no}"];
        }
        if ($c['insurance'] > 0) {
            $lines[] = ['gl' => $p->insurance_payable_gl_id ?? '@insurance_payable', 'credit' => $c['insurance'], 'loan_id' => $loan->id, 'member_id' => $mid, 'narration' => "Insurance {$loan->loan_no}"];
        }
        if ($c['interest'] > 0) {
            $lines[] = ['gl' => $p->interest_receivable_gl_id, 'credit' => $c['interest'], 'loan_id' => $loan->id, 'member_id' => $mid, 'narration' => "Interest {$loan->loan_no}"];
            // Interest previously held in suspense (non-performing) is recognised as income on receipt
            $susp = money(min($c['interest'], (float) $loan->interest_in_suspense));
            if ($susp > 0) {
                $lines[] = ['gl' => '@interest_suspense', 'debit' => $susp, 'loan_id' => $loan->id, 'narration' => 'Interest suspense released'];
                $lines[] = ['gl' => $p->interest_income_gl_id, 'credit' => $susp, 'loan_id' => $loan->id, 'narration' => 'Interest recognised on receipt'];
                $c['suspense_released'] = $susp;
            }
        }
        if ($c['principal'] > 0) {
            $lines[] = ['gl' => $p->principal_gl_id, 'credit' => $c['principal'], 'loan_id' => $loan->id, 'member_id' => $mid, 'narration' => "Principal {$loan->loan_no}"];
        }

        return [$lines, $c, $rest];
    }

    public function applyRepayment(Loan $loan, array $c, Journal $j, ?string $channel = null, ?string $ref = null, string $type = 'repayment'): void
    {
        $loan = Loan::lockForUpdate()->find($loan->id);
        $loan->penalty_balance = money($loan->penalty_balance - $c['penalty']);
        $loan->insurance_balance = money($loan->insurance_balance - $c['insurance']);
        $loan->interest_balance = money($loan->interest_balance - $c['interest']);
        $loan->principal_balance = money($loan->principal_balance - $c['principal']);
        $loan->interest_in_suspense = money(max(0, $loan->interest_in_suspense - ($c['suspense_released'] ?? 0)));
        $loan->last_payment_date = business_date();
        $loan->save();
        $total = money($c['penalty'] + $c['insurance'] + $c['interest'] + $c['principal']);
        LoanTransaction::create(['loan_id' => $loan->id, 'journal_id' => $j->id, 'transaction_date' => $j->transaction_date, 'type' => $type,
            'description' => ucfirst(str_replace('_', ' ', $type)).($channel ? " via {$channel}" : ''), 'amount' => $total,
            'principal' => $c['principal'], 'interest' => $c['interest'], 'penalty' => $c['penalty'], 'insurance' => $c['insurance'],
            'balance_after' => $loan->principal_balance, 'channel' => $channel, 'reference' => $ref]);
        $this->reallocateSchedule($loan);
        $this->computeArrears($loan, business_date());
        $this->releaseGuarantors($loan);
        if ($loan->totalOutstanding() <= 0.004) {
            $loan->update(['status' => 'closed', 'closed_date' => business_date(), 'arrears_amount' => 0, 'days_in_arrears' => 0, 'risk_class' => 'performing']);
            $this->releaseGuarantors($loan, true);
            $this->sms->notify($loan->member, 'loan_cleared', ['LoanNo' => $loan->loan_no]);
        }
    }

    /** Re-apply all principal and interest paid to instalments in due-date order (FIFO). */
    public function reallocateSchedule(Loan $loan): void
    {
        $loan->refresh();
        $principalPaid = max(0, (float) $loan->schedules()->sum('principal_due') - (float) $loan->principal_balance);
        $interestCharged = (float) $loan->schedules()->where('interest_charged', true)->sum('interest_due');
        $interestPaid = max(0, $interestCharged - (float) $loan->interest_balance);
        foreach ($loan->schedules()->orderBy('installment_no')->get() as $s) {
            $pp = money(min((float) $s->principal_due, $principalPaid));
            $ip = $s->interest_charged ? money(min((float) $s->interest_due, $interestPaid)) : 0;
            $principalPaid -= $pp;
            $interestPaid -= $ip;
            $paid = $pp >= $s->principal_due - 0.004 && ($ip >= $s->interest_due - 0.004 || ! $s->interest_charged && $s->interest_due == 0);
            $s->update(['principal_paid' => $pp, 'interest_paid' => $ip,
                'status' => $paid && ($s->interest_charged || $s->interest_due == 0) ? 'paid' : ($pp + $ip > 0 ? 'partial' : 'pending'),
                'paid_date' => $paid ? ($s->paid_date ?? business_date()) : null]);
        }
    }

    /** Arrears = instalments due to date not yet paid (tolerance from collections setup). */
    public function computeArrears(Loan $loan, Carbon $date): void
    {
        $tolerance = (float) setting('collections.arrears_tolerance', 100);
        $due = $loan->schedules()->where('due_date', '<=', $date->toDateString())->get();
        $arrears = 0;
        $oldest = null;
        foreach ($due as $s) {
            $unpaid = (float) $s->principal_due + (float) $s->interest_due - (float) $s->principal_paid - (float) $s->interest_paid;
            if ($unpaid > 0.004) {
                $arrears += $unpaid;
                $oldest ??= $s->due_date;
            }
        }
        $arrears = money(min($arrears, $loan->totalOutstanding()));
        $dia = ($arrears > $tolerance && $oldest) ? (int) $oldest->diffInDays($date) : 0;
        if ($loan->maturity_date && $date->gt($loan->maturity_date) && $loan->totalOutstanding() > $tolerance) {
            $arrears = $loan->totalOutstanding();
            $dia = max($dia, (int) $loan->maturity_date->diffInDays($date));
        }
        $class = ProvisioningClass::where('min_days', '<=', $dia)->where(fn ($q) => $q->whereNull('max_days')->orWhere('max_days', '>=', $dia))->orderBy('sort')->first();
        $loan->update(['arrears_amount' => $arrears > $tolerance ? $arrears : 0, 'days_in_arrears' => $dia, 'risk_class' => $class?->code ?? $loan->risk_class]);
    }

    /** EOD: recognise interest on instalments falling due (reducing balance uses actual outstanding principal). */
    public function chargeDueInterest(Loan $loan, Carbon $date): float
    {
        $total = 0;
        foreach ($loan->schedules()->where('interest_charged', false)->where('due_date', '<=', $date->toDateString())->orderBy('installment_no')->get() as $s) {
            $p = $loan->product;
            $amount = $loan->interest_method === 'flat' ? (float) $s->interest_due
                : money(max(0, (float) $loan->fresh()->principal_balance) * $this->monthlyRate((float) $loan->interest_rate, $p->rate_basis));
            $s->update(['interest_due' => $amount, 'total_due' => money($s->principal_due + $amount), 'interest_charged' => true]);
            if ($amount > 0) {
                $this->postInterest($loan, $amount, "Interest instalment {$s->installment_no}", $s->due_date);
                $total += $amount;
            }
        }

        return $total;
    }

    public function postInterest(Loan $loan, float $amount, string $desc, $date = null): void
    {
        $p = $loan->product;
        $suspend = (bool) ProvisioningClass::where('code', $loan->risk_class)->value('suspend_interest');
        $j = $this->posting->post(['narration' => "{$desc} {$loan->loan_no}", 'source' => 'eod', 'type' => 'LN-INT', 'date' => business_date(), 'branch_id' => $loan->branch_id, 'lines' => [
            ['gl' => $p->interest_receivable_gl_id, 'debit' => $amount, 'loan_id' => $loan->id, 'member_id' => $loan->member_id],
            ['gl' => $suspend ? '@interest_suspense' : $p->interest_income_gl_id, 'credit' => $amount, 'loan_id' => $loan->id],
        ]]);
        $loan->interest_balance = money($loan->interest_balance + $amount);
        if ($suspend) {
            $loan->interest_in_suspense = money($loan->interest_in_suspense + $amount);
        }
        $loan->save();
        LoanTransaction::create(['loan_id' => $loan->id, 'journal_id' => $j->id, 'transaction_date' => business_date(), 'type' => 'interest', 'description' => $desc, 'amount' => $amount, 'interest' => $amount, 'balance_after' => $loan->principal_balance]);
    }

    /** Penalty on arrears, charged monthly after the grace days (memo; recognised as income on receipt). */
    public function applyPenalty(Loan $loan, Carbon $date): float
    {
        $p = $loan->product;
        if ((float) $p->penalty_rate <= 0 || $loan->arrears_amount <= 0 || $loan->days_in_arrears <= $p->penalty_grace_days) {
            return 0;
        }
        if (($loan->days_in_arrears - $p->penalty_grace_days) % 30 !== 1) {
            return 0;
        }
        $amt = money((float) $loan->arrears_amount * (float) $p->penalty_rate / 100);
        if ($p->penalty_cap) {
            $amt = min($amt, max(0, (float) $p->penalty_cap - (float) $loan->penalty_balance));
        }
        if ($amt <= 0) {
            return 0;
        }
        $loan->increment('penalty_balance', $amt);
        LoanTransaction::create(['loan_id' => $loan->id, 'transaction_date' => $date, 'type' => 'penalty', 'description' => "Late payment penalty ({$p->penalty_rate}% of arrears)", 'amount' => $amt, 'penalty' => $amt, 'balance_after' => $loan->principal_balance]);

        return $amt;
    }

    /** Pro-rata interest since the last due date (used for settlements and top-ups). */
    public function accruedInterestToDate(Loan $loan): float
    {
        if ($loan->interest_method === 'flat') {
            return 0;
        }
        $last = $loan->schedules()->where('interest_charged', true)->max('due_date') ?? $loan->disbursement_date;
        $days = Carbon::parse($last)->diffInDays(business_date());

        return money((float) $loan->principal_balance * $this->monthlyRate((float) $loan->interest_rate, $loan->product->rate_basis) * min(30, $days) / 30);
    }

    public function chargeAccruedToDate(Loan $loan): void
    {
        $acc = $this->accruedInterestToDate($loan);
        if ($acc > 0) {
            $this->postInterest($loan, $acc, 'Interest to settlement date');
            $loan->schedules()->where('interest_charged', false)->update(['interest_due' => 0, 'total_due' => DB::raw('principal_due'), 'interest_charged' => true]);
        }
    }

    public function settlement(Loan $loan): array
    {
        $accrued = $this->accruedInterestToDate($loan);
        $feePct = (float) setting('loans.early_repayment_fee_percent', 0);
        $fee = money((float) $loan->principal_balance * $feePct / 100);
        $total = money($loan->totalOutstanding() + $accrued + $fee);

        return ['principal' => (float) $loan->principal_balance, 'interest' => (float) $loan->interest_balance, 'accrued_interest' => $accrued,
            'penalty' => (float) $loan->penalty_balance, 'insurance' => (float) $loan->insurance_balance, 'early_repayment_fee' => $fee, 'total' => $total];
    }

    /** Reschedule: regenerate remaining instalments over a new period (approved through workflow). */
    public function restructure(Loan $loan, int $newPeriod): void
    {
        DB::transaction(function () use ($loan, $newPeriod) {
            $loan->schedules()->where('status', '!=', 'paid')->where('interest_charged', false)->delete();
            $next = (int) $loan->schedules()->max('installment_no');
            $start = Carbon::parse($loan->schedules()->max('due_date') ?? business_date());
            $rows = $this->schedule((float) $loan->principal_balance, (float) $loan->interest_rate, $newPeriod, $loan->interest_method, $start, 0, $loan->product->rate_basis);
            foreach ($rows as $r) {
                $r['installment_no'] += $next;
                $loan->schedules()->create($r);
            }
            // Charged-but-unpaid instalments roll into the new schedule's principal
            $loan->schedules()->where('status', '!=', 'paid')->where('interest_charged', true)->update(['principal_due' => DB::raw('principal_paid')]);
            $loan->update(['is_restructured' => true, 'period_months' => $loan->period_months + $newPeriod, 'maturity_date' => end($rows)['due_date'], 'installment_amount' => $rows[0]['total_due']]);
            $this->reallocateSchedule($loan);
            $this->computeArrears($loan, business_date());
        });
    }
}
