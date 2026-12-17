<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\DividendLine;
use App\Models\DividendRun;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Module 15: Dividends on shares and interest (rebate) on non-withdrawable deposits. */
class DividendService
{
    public function __construct(protected PostingService $posting, protected SmsService $sms) {}

    /** Balance at a date from the sub-ledger. */
    protected function balanceAt(Account $acc, Carbon $date): float
    {
        $t = AccountTransaction::where('account_id', $acc->id)->where('transaction_date', '<=', $date->toDateString())->orderByDesc('transaction_date')->orderByDesc('id')->first();

        return (float) ($t->balance_after ?? 0);
    }

    /** Weighted average: each month's closing balance x months remaining / 12 (spec section 18). */
    public function weightedBalance(?Account $acc, int $year, string $basis): float
    {
        if (! $acc) {
            return 0;
        }
        if ($basis === 'closing_balance') {
            return $this->balanceAt($acc, Carbon::create($year, 12, 31));
        }
        // Opening balance earns for the full year; monthly net increases earn for the months remaining.
        $opening = $this->balanceAt($acc, Carbon::create($year - 1, 12, 31));
        $w = $opening;
        $prev = $opening;
        for ($m = 1; $m <= 12; $m++) {
            $close = $this->balanceAt($acc, Carbon::create($year, $m, 1)->endOfMonth());
            $w += ($close - $prev) * (12 - $m) / 12;
            $prev = $close;
        }

        return money(max(0, $w));
    }

    public function compute(int $year, float $shareRate, float $depositRate, string $type = 'simulation', ?string $resolution = null): DividendRun
    {
        return DB::transaction(function () use ($year, $shareRate, $depositRate, $type, $resolution) {
            $basis = setting('dividends.computation_basis', 'weighted_monthly');
            $run = DividendRun::create([
                'year' => $year, 'type' => $type, 'basis' => $basis, 'share_rate' => $shareRate, 'deposit_rate' => $depositRate,
                'dividend_wht_rate' => setting('tax.wht_dividend_rate', 5), 'interest_wht_rate' => setting('tax.wht_interest_rate', 15),
                'resolution_ref' => $resolution, 'status' => 'computed', 'created_by' => staff_id(),
            ]);
            $minShares = (float) setting('dividends.min_shares_for_eligibility', 0);
            $members = Member::whereIn('status', ['active', 'dormant'])->where(fn ($q) => $q->whereNull('joined_date')->orWhereYear('joined_date', '<=', $year))->get();
            $deduct = (bool) setting('dividends.deduct_arrears', true);
            foreach ($members as $m) {
                $share = $m->account('share');
                $dep = $m->account('deposit');
                $sb = $this->weightedBalance($share, $year, $basis);
                $db = $this->weightedBalance($dep, $year, $basis);
                if ($share && (float) $share->balance < $minShares) {
                    $sb = 0;
                }
                $gd = money($sb * $shareRate / 100);
                $gi = money($db * $depositRate / 100);
                if ($gd + $gi <= 0) {
                    continue;
                }
                $wd = money($gd * $run->dividend_wht_rate / 100);
                $wi = money($gi * $run->interest_wht_rate / 100);
                $net = $gd + $gi - $wd - $wi;
                $details = [];
                $ded = 0;
                if ($deduct) {
                    foreach ($m->loans()->where('status', 'disbursed')->where('arrears_amount', '>', 0)->get() as $l) {
                        $x = min((float) $l->arrears_amount, $net - $ded);
                        if ($x > 0) {
                            $details[] = ['type' => 'loan_arrears', 'loan_id' => $l->id, 'loan_no' => $l->loan_no, 'amount' => money($x)];
                            $ded += $x;
                        }
                    }
                }
                DividendLine::create([
                    'dividend_run_id' => $run->id, 'member_id' => $m->id, 'share_balance' => $sb, 'deposit_balance' => $db,
                    'gross_dividend' => $gd, 'gross_interest' => $gi, 'wht_dividend' => $wd, 'wht_interest' => $wi, 'deductions' => money($ded),
                    'deduction_details' => $details, 'net_amount' => money($net - $ded),
                    'payout_option' => setting('dividends.default_payout', is_dt_sacco() ? 'fosa' : 'mpesa'),
                ]);
            }
            $lines = $run->lines();
            $run->update([
                'member_count' => $lines->count(), 'total_dividend' => $lines->sum('gross_dividend'), 'total_interest' => $lines->sum('gross_interest'),
                'total_wht' => $lines->sum(DB::raw('wht_dividend + wht_interest')), 'total_deductions' => $lines->sum('deductions'), 'total_net' => $lines->sum('net_amount'),
            ]);

            return $run->fresh();
        });
    }

    /** Appropriation: DR retained earnings (dividends) / interest expense, CR payables and WHT. */
    public function post(DividendRun $run): void
    {
        DB::transaction(function () use ($run) {
            if ($run->type !== 'final' || $run->status !== 'approved') {
                throw new BusinessException('Only approved final runs can be posted.');
            }
            $wd = (float) $run->lines()->sum('wht_dividend');
            $wi = (float) $run->lines()->sum('wht_interest');
            $j = $this->posting->post(['narration' => "Dividend & interest on deposits {$run->year} ({$run->resolution_ref})", 'source' => 'dividend', 'type' => 'DIV-DECL', 'lines' => [
                ['gl' => '@retained_earnings', 'debit' => $run->total_dividend],
                ['gl' => '@interest_on_deposits_expense', 'debit' => $run->total_interest],
                ['gl' => '@dividends_payable', 'credit' => money($run->total_dividend - $wd)],
                ['gl' => '@interest_on_deposits_payable', 'credit' => money($run->total_interest - $wi)],
                ['gl' => '@wht_payable', 'credit' => money($wd + $wi)],
            ]]);
            $run->update(['status' => 'posted', 'journal_id' => $j->id]);
        });
    }

    /** Pay out per member option: FOSA instant, capitalise, M-Pesa B2C batch, bank file. */
    public function payout(DividendRun $run): array
    {
        if ($run->status !== 'posted') {
            throw new BusinessException('Post the dividend run before paying out.');
        }
        $stats = ['paid' => 0, 'queued' => 0, 'failed' => 0];
        foreach ($run->lines()->where('payout_status', 'pending')->get() as $line) {
            try {
                $this->payLine($line, $stats);
            } catch (\Throwable $e) {
                $line->update(['payout_status' => 'failed', 'payout_reference' => substr($e->getMessage(), 0, 190)]);
                $stats['failed']++;
            }
        }
        if (! $run->lines()->whereIn('payout_status', ['pending', 'failed'])->exists()) {
            $run->update(['status' => 'paid']);
        }

        return $stats;
    }

    protected function payLine(DividendLine $line, array &$stats): void
    {
        $m = $line->member;
        $netDiv = money($line->gross_dividend - $line->wht_dividend);
        $netInt = money($line->gross_interest - $line->wht_interest);
        $debits = [['gl' => '@dividends_payable', 'debit' => $netDiv, 'member_id' => $m->id], ['gl' => '@interest_on_deposits_payable', 'debit' => $netInt, 'member_id' => $m->id]];
        $loanApps = [];
        $credits = [];
        foreach ($line->deduction_details ?? [] as $d) {
            if ($d['type'] === 'loan_arrears' && ($loan = \App\Models\Loan::find($d['loan_id']))) {
                [$l, $c] = app(LoanService::class)->repaymentLines($loan, (float) $d['amount']);
                $credits = array_merge($credits, $l);
                $loanApps[] = [$loan, $c];
            }
        }
        $net = (float) $line->net_amount;
        $option = $line->payout_option;
        if ($option === 'mpesa' && $net > 0) {
            // Deductions now; the net goes as a B2C batch item and posts on success
            if ($credits) {
                $j = $this->posting->post(['narration' => "Dividend deductions {$m->member_no}", 'source' => 'dividend', 'type' => 'DIV-DED', 'lines' => array_merge([
                    ['gl' => '@dividends_payable', 'debit' => money($line->deductions)]], $credits)]);
                foreach ($loanApps as [$loan, $c]) {
                    app(LoanService::class)->applyRepayment($loan, $c, $j, 'dividend');
                }
            }
            $b = app(MpesaService::class)->requestB2c(['originator_type' => 'dividend', 'originator_id' => $line->id, 'member' => $m, 'amount' => $net]);
            $line->update(['payout_reference' => $b->internal_ref]);
            $stats['queued']++;

            return;
        }
        $target = match ($option) {
            'capitalise_shares' => $m->account('share'),
            'capitalise_deposits' => $m->account('deposit'),
            'fosa' => $m->account('savings') ?? $m->account('deposit'),
            default => null,
        };
        if ($net > 0) {
            $credits[] = $target ? ['gl' => $target->glAccountId(), 'credit' => $net, 'account_id' => $target->id, 'member_id' => $m->id, 'narration' => "Dividend/interest {$line->run->year}"]
                : ['gl' => '@member_refunds_payable', 'credit' => $net, 'member_id' => $m->id, 'narration' => 'Dividend payable by bank'];
        }
        $j = $this->posting->post(['narration' => "Dividend & interest payout {$line->run->year} {$m->member_no}", 'source' => 'dividend', 'type' => 'DIV-PAY', 'lines' => array_merge($debits, $credits)]);
        foreach ($loanApps as [$loan, $c]) {
            app(LoanService::class)->applyRepayment($loan, $c, $j, 'dividend');
        }
        $line->update(['payout_status' => 'paid', 'payout_reference' => $j->journal_no]);
        $this->notify($line);
        $stats['paid']++;
    }

    /** Called when an M-Pesa B2C dividend payout succeeds. */
    public function markPaid(int $lineId, string $ref, int $b2cGl): void
    {
        $line = DividendLine::findOrFail($lineId);
        $net = (float) $line->net_amount;
        $divPortion = min($net, money($line->gross_dividend - $line->wht_dividend - $line->deductions));
        $this->posting->post(['narration' => "Dividend M-Pesa payout {$ref}", 'source' => 'dividend', 'type' => 'DIV-PAY', 'channel' => 'mpesa', 'reference' => $ref, 'lines' => [
            ['gl' => '@dividends_payable', 'debit' => max(0, $divPortion), 'member_id' => $line->member_id],
            ['gl' => '@interest_on_deposits_payable', 'debit' => money($net - max(0, $divPortion)), 'member_id' => $line->member_id],
            ['gl' => $b2cGl, 'credit' => $net],
        ]]);
        $line->update(['payout_status' => 'paid', 'payout_reference' => $ref]);
        $this->notify($line);
    }

    protected function notify(DividendLine $l): void
    {
        $this->sms->notify($l->member, 'dividend_paid', ['Year' => $l->run->year, 'Amount' => money($l->gross_dividend + $l->gross_interest),
            'Tax' => money($l->wht_dividend + $l->wht_interest), 'Deductions' => $l->deductions, 'Net' => $l->net_amount]);
    }
}
