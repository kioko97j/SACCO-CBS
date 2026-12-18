<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\AccountHold;
use App\Models\DepositProduct;
use App\Models\Journal;
use App\Models\Loan;
use App\Models\Member;
use App\Models\SavingsProduct;
use App\Models\ShareProduct;
use Illuminate\Support\Facades\DB;

/**
 * Member accounts (Modules 4, 5, 6) and the universal receipt engine used by every
 * inflow channel (M-Pesa, bank, teller, check-off, internal transfers).
 */
class AccountService
{
    public function __construct(
        protected PostingService $posting,
        protected NumberingService $numbers,
        protected ChargeService $charges,
        protected SmsService $sms,
    ) {}

    /** On approval: open Share Capital, Non-Withdrawable Deposits and (DT only) Ordinary FOSA Savings. */
    public function openDefaultAccounts(Member $m): void
    {
        $products = [
            'share' => ShareProduct::where('is_default', true)->where('is_active', true)->first() ?? ShareProduct::where('is_active', true)->first(),
            'deposit' => DepositProduct::where('is_default', true)->where('is_active', true)->first() ?? DepositProduct::where('is_active', true)->first(),
        ];
        if (is_dt_sacco()) {
            $products['savings'] = SavingsProduct::where('is_default', true)->where('is_active', true)->first();
        }
        foreach ($products as $type => $p) {
            if ($p && ! $m->accounts()->where('product_type', $type)->where('product_id', $p->id)->exists()) {
                $this->open($m, $type, $p);
            }
        }
    }

    public function open(Member $m, string $type, ShareProduct|DepositProduct|SavingsProduct $p, array $extra = []): Account
    {
        if ($type === 'savings' && ! is_dt_sacco()) {
            throw new BusinessException('FOSA savings are only available to Deposit-Taking SACCOs.');
        }
        $needsFunding = $type === 'savings' && (float) $p->opening_balance > 0;

        return Account::create(array_merge([
            'account_no' => $this->numbers->accountNumber($p->code, $m->branch_id),
            'member_id' => $m->id,
            'product_type' => $type,
            'product_id' => $p->id,
            'name' => $p->name,
            'status' => $needsFunding ? 'pending' : 'active',
            'branch_id' => $m->branch_id,
            'opened_at' => business_date(),
        ], $extra));
    }

    /**
     * Receive money for a member and allocate it.
     *
     * $o: member (Member|null), target (share|deposit|savings|account|loan|registration|default),
     *     target_id, amount, debit_gl, narration, channel, reference, type, source, notify(bool)
     */
    public function receive(array $o): Journal
    {
        return DB::transaction(function () use ($o) {
            $amount = money($o['amount']);
            if ($amount <= 0) {
                throw new BusinessException('Amount must be greater than zero.');
            }
            /** @var Member $m */
            $m = $o['member'];
            $memberId = $m?->id;
            [$credits, $loanApps, $summary] = $this->allocationLines($m, $o['target'] ?? 'default', $o['target_id'] ?? null, $amount);

            $journal = $this->posting->post([
                'narration' => $o['narration'] ?? ('Receipt '.($m?->member_no ?? '')),
                'source' => $o['source'] ?? $o['channel'] ?? 'system',
                'type' => $o['type'] ?? 'RECEIPT',
                'channel' => $o['channel'] ?? null,
                'reference' => $o['reference'] ?? null,
                'date' => $o['date'] ?? null,
                'branch_id' => $o['branch_id'] ?? $m?->branch_id,
                'lines' => array_merge([['gl' => $o['debit_gl'], 'debit' => $amount, 'member_id' => $memberId, 'account_id' => $o['debit_account_id'] ?? null, 'narration' => $o['narration'] ?? null]], $credits),
            ]);
            foreach ($loanApps as [$loan, $components]) {
                app(LoanService::class)->applyRepayment($loan, $components, $journal, $o['channel'] ?? null, $o['reference'] ?? null);
            }

            if (($o['notify'] ?? true) && $m) {
                $first = $summary[0] ?? ['label' => 'account', 'balance' => null];
                $this->sms->notify($m, 'deposit_received', [
                    'Amount' => $amount, 'Channel' => strtoupper($o['channel'] ?? ''), 'Ref' => $o['reference'] ?? $journal->journal_no,
                    'Account' => implode(', ', array_column($summary, 'label')), 'Balance' => $first['balance'] ?? '',
                ]);
            }

            return $journal;
        });
    }

    /** @return array{0: array, 1: array, 2: array} [credit lines, loan applications, summary] */
    public function allocationLines(?Member $m, string $target, ?int $targetId, float $amount): array
    {
        $lines = [];
        $loanApps = [];
        $summary = [];
        $addAcc = function (Account $acc, float $amt, string $label) use (&$lines, &$summary, $m) {
            $lines[] = ['gl' => $acc->glAccountId(), 'credit' => $amt, 'account_id' => $acc->id, 'member_id' => $m?->id, 'narration' => $label];
            $summary[] = ['label' => $label, 'amount' => $amt, 'balance' => money($acc->balance + $amt)];
        };

        if (! $m) {
            return [[['gl' => '@mpesa_suspense', 'credit' => $amount, 'narration' => 'Unidentified receipt']], [], [['label' => 'Suspense', 'amount' => $amount]]];
        }

        if ($m->status === 'applicant' || $target === 'registration') {
            $m->increment('registration_fee_paid', $amount);
            $gl = $m->status === 'applicant' ? '@registration_suspense' : '@registration_income';
            $lines[] = ['gl' => $gl, 'credit' => $amount, 'member_id' => $m->id, 'narration' => 'Registration fee'];

            return [$lines, [], [['label' => 'Registration fee', 'amount' => $amount]]];
        }

        if (in_array($m->status, ['withdrawn', 'deceased', 'rejected'])) {
            throw new BusinessException("Member {$m->member_no} is {$m->status}; receipts are not allowed.");
        }

        switch ($target) {
            case 'share':
            case 'deposit':
            case 'savings':
                $acc = $m->account($target) ?? throw new BusinessException("Member has no {$target} account.");
                $addAcc($acc, $amount, ucfirst($target === 'share' ? 'Share capital' : ($target === 'deposit' ? 'Deposits' : 'Savings')));
                break;
            case 'account':
                $acc = Account::where('member_id', $m->id)->findOrFail($targetId);
                $addAcc($acc, $amount, $acc->name);
                break;
            case 'loan':
                $loan = $targetId ? Loan::where('member_id', $m->id)->findOrFail($targetId) : $this->defaultLoan($m);
                if (! $loan) {
                    throw new BusinessException('Member has no active loan.');
                }
                [$l, $c, $rest] = app(LoanService::class)->repaymentLines($loan, $amount);
                $lines = array_merge($lines, $l);
                $loanApps[] = [$loan, $c];
                $summary[] = ['label' => "Loan {$loan->loan_no}", 'amount' => $amount - $rest, 'balance' => money($loan->totalOutstanding() - ($amount - $rest))];
                if ($rest > 0) { // overpayment held as advance / to deposits
                    $dep = $m->account('deposit');
                    $addAcc($dep, $rest, 'Deposits (loan overpayment)');
                }
                break;
            default: // member's default allocation priority
                $remaining = $amount;
                foreach ((array) setting('membership.allocation_priority', ['shares', 'loan_arrears', 'deposits']) as $step) {
                    if ($remaining <= 0) {
                        break;
                    }
                    if ($step === 'shares' && ($acc = $m->account('share'))) {
                        $p = $acc->productModel();
                        $min = (float) $p->min_shares * (float) $p->par_value;
                        $short = max(0, $min - (float) $acc->balance);
                        $amt = min($short, $remaining);
                        if ($amt > 0) {
                            $addAcc($acc, $amt, 'Share capital');
                            $remaining -= $amt;
                        }
                    } elseif ($step === 'loan_arrears') {
                        foreach ($m->loans()->where('status', 'disbursed')->where('arrears_amount', '>', 0)->orderBy('disbursement_date')->get() as $loan) {
                            $amt = min((float) $loan->arrears_amount, $remaining);
                            if ($amt <= 0) {
                                continue;
                            }
                            [$l, $c, $rest] = app(LoanService::class)->repaymentLines($loan, $amt);
                            $lines = array_merge($lines, $l);
                            $loanApps[] = [$loan, $c];
                            $summary[] = ['label' => "Loan {$loan->loan_no}", 'amount' => $amt - $rest];
                            $remaining -= ($amt - $rest);
                        }
                    } elseif ($step === 'deposits' && ($acc = $m->account('deposit'))) {
                        $addAcc($acc, $remaining, 'Deposits');
                        $remaining = 0;
                    } elseif ($step === 'savings' && is_dt_sacco() && ($acc = $m->account('savings'))) {
                        $addAcc($acc, $remaining, 'Savings');
                        $remaining = 0;
                    }
                }
                if ($remaining > 0.004) {
                    $acc = $m->account('deposit') ?? $m->account('savings') ?? throw new BusinessException('No account to receive the balance.');
                    $addAcc($acc, money($remaining), $acc->name);
                }
        }

        return [$lines, $loanApps, $summary];
    }

    /** Loan target without a specific loan: oldest loan in arrears, then other loans. */
    public function defaultLoan(Member $m): ?Loan
    {
        return $m->loans()->where('status', 'disbursed')->orderByDesc('arrears_amount')->orderBy('disbursement_date')->first();
    }

    /**
     * Withdraw from a savings account with channel charges (Module 6, section 9.2).
     * $creditGl is the channel GL (till, B2C utility, bank).
     */
    public function withdraw(Account $acc, float $amount, string $channel, int|string $creditGl, array $meta = []): Journal
    {
        return DB::transaction(function () use ($acc, $amount, $channel, $creditGl, $meta) {
            $acc = Account::lockForUpdate()->find($acc->id);
            $this->assertCanWithdraw($acc, $amount, $channel, $meta['hold_id'] ?? null);
            $c = $this->withdrawalCharge($acc, $amount, $channel);
            $lines = [
                ['gl' => $acc->glAccountId(), 'debit' => money($amount + $c['total']), 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => $meta['narration'] ?? "Withdrawal via {$channel}", 'allow_negative' => false],
                ['gl' => $creditGl, 'credit' => $amount, 'member_id' => $acc->member_id],
            ];
            $lines = array_merge($lines, $this->charges->creditLines($c, $acc->member_id));
            if (! empty($meta['hold_id'])) {
                $this->releaseHold(AccountHold::find($meta['hold_id']));
            }
            $j = $this->posting->post([
                'narration' => $meta['narration'] ?? "Withdrawal {$acc->account_no} via {$channel}",
                'source' => $meta['source'] ?? $channel, 'type' => 'WDL-'.strtoupper($channel), 'channel' => $channel,
                'reference' => $meta['reference'] ?? null, 'branch_id' => $acc->branch_id, 'lines' => $lines,
            ]);
            $acc->refresh();
            $this->sms->notify($acc->member, 'withdrawal', ['Amount' => $amount, 'Charge' => $c['total'], 'Channel' => strtoupper($channel), 'Account' => $acc->account_no, 'Balance' => $acc->balance, 'Ref' => $meta['reference'] ?? $j->journal_no]);

            return $j;
        });
    }

    public function withdrawalCharge(Account $acc, float $amount, string $channel): array
    {
        $p = $acc->productModel();
        $code = match ($channel) {
            'mpesa' => $p->withdrawal_charge_mpesa ?? null,
            'bank' => $p->withdrawal_charge_bank ?? null,
            default => $p->withdrawal_charge_counter ?? null,
        };
        $c = $this->charges->compute($code, $amount);
        if (! empty($c['blocked'])) {
            throw new BusinessException("Withdrawals of this amount are not allowed via {$channel}.");
        }

        return $c;
    }

    public function assertCanWithdraw(Account $acc, float $amount, string $channel, ?int $ignoreHoldId = null): void
    {
        if ($acc->product_type !== 'savings') {
            throw new BusinessException('Only FOSA savings accounts are withdrawable. Shares and BOSA deposits are refundable only on exit.');
        }
        if (! is_dt_sacco()) {
            throw new BusinessException('Withdrawals require a Deposit-Taking licence.');
        }
        if ($acc->status === 'dormant') {
            throw new BusinessException('Account is dormant. The member must re-verify KYC to reactivate it before withdrawing.');
        }
        if ($acc->status !== 'active') {
            throw new BusinessException("Account is {$acc->status}.");
        }
        $p = $acc->productModel();
        if ($p->withdrawals_locked && (! $acc->target_date || $acc->target_date->isFuture())) {
            throw new BusinessException('This product is locked until the goal date.');
        }
        $limits = $p->withdrawal_limits[$channel] ?? null;
        if ($limits) {
            if (! empty($limits['per_txn']) && $amount > (float) $limits['per_txn']) {
                throw new BusinessException("Amount exceeds the {$channel} per-transaction limit of ".number_format($limits['per_txn']));
            }
            if (! empty($limits['daily'])) {
                $today = (float) $acc->transactions()->whereDate('transaction_date', business_date())->where('channel', $channel)->sum('debit');
                if ($today + $amount > (float) $limits['daily']) {
                    throw new BusinessException("Amount exceeds the {$channel} daily limit of ".number_format($limits['daily']));
                }
            }
        }
        $c = $this->withdrawalCharge($acc, $amount, $channel);
        $hold = $ignoreHoldId ? (float) AccountHold::where('id', $ignoreHoldId)->where('status', 'active')->value('amount') : 0;
        $available = $acc->available_balance + $hold;
        if ($amount + $c['total'] > $available + 0.004) {
            throw new BusinessException('Insufficient available balance (amount + charges + minimum balance). Available: KES '.number_format($available, 2));
        }
    }

    public function placeHold(Account $acc, float $amount, string $reason, ?string $ref = null): AccountHold
    {
        return DB::transaction(function () use ($acc, $amount, $reason, $ref) {
            $acc = Account::lockForUpdate()->find($acc->id);
            $h = AccountHold::create(['account_id' => $acc->id, 'amount' => $amount, 'reason' => $reason, 'reference' => $ref, 'created_by' => staff_id()]);
            $acc->increment('hold_amount', $amount);

            return $h;
        });
    }

    public function releaseHold(?AccountHold $h): void
    {
        if (! $h || $h->status !== 'active') {
            return;
        }
        $h->update(['status' => 'released', 'released_at' => now()]);
        Account::whereKey($h->account_id)->decrement('hold_amount', $h->amount);
    }

    /** Internal transfer between two member accounts (own or another member). */
    public function transfer(Account $from, Account $to, float $amount, string $narration, string $channel = 'internal'): Journal
    {
        if ($from->product_type !== 'savings') {
            throw new BusinessException('Transfers can only originate from a FOSA savings account.');
        }
        $this->assertCanWithdraw($from, $amount, 'transfer');

        return $this->posting->post([
            'narration' => $narration, 'source' => $channel, 'type' => 'TRF', 'channel' => $channel,
            'lines' => [
                ['gl' => $from->glAccountId(), 'debit' => $amount, 'account_id' => $from->id, 'member_id' => $from->member_id, 'narration' => "Transfer to {$to->account_no}"],
                ['gl' => $to->glAccountId(), 'credit' => $amount, 'account_id' => $to->id, 'member_id' => $to->member_id, 'narration' => "Transfer from {$from->account_no}"],
            ],
        ]);
    }

    /** Free deposits: deposit balance less deposits pledged as guarantees. */
    public function freeDeposits(Member $m): float
    {
        $dep = $m->account('deposit');

        return $dep ? max(0, money($dep->balance - $dep->pledged_amount)) : 0.0;
    }
}
