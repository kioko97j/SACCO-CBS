<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\FdProduct;
use App\Models\FixedDeposit;
use App\Models\Member;
use App\Models\MpesaTransaction;
use Illuminate\Support\Facades\DB;

/** Module 7: Fixed (term) deposits. */
class FixedDepositService
{
    public function __construct(protected PostingService $posting, protected NumberingService $numbers, protected SmsService $sms, protected AccountService $accounts) {}

    public function rateFor(FdProduct $p, int $term, float $amount): float
    {
        $best = null;
        foreach ($p->rate_matrix ?? [] as $r) {
            if ((int) $r['term'] === $term && $amount >= (float) ($r['min'] ?? 0) && (empty($r['max']) || $amount <= (float) $r['max'])) {
                $best = (float) $r['rate'];
            }
        }
        if ($best === null) {
            throw new BusinessException("No rate configured for a {$term}-month term at this amount.");
        }

        return $best;
    }

    public function book(Member $m, FdProduct $p, array $d): FixedDeposit
    {
        if (! is_dt_sacco()) {
            throw new BusinessException('Fixed deposits require a Deposit-Taking licence.');
        }
        $amount = money($d['amount']);
        $term = (int) $d['term_months'];
        if (! in_array($term, array_map('intval', $p->terms ?? []))) {
            throw new BusinessException('Term not offered on this product.');
        }
        if ($amount < (float) $p->min_amount) {
            throw new BusinessException('Minimum investment is KES '.number_format($p->min_amount));
        }
        $matrix = $this->rateFor($p, $term, $amount);
        $rate = isset($d['rate']) && $d['rate'] !== '' ? (float) $d['rate'] : $matrix;
        $override = abs($rate - $matrix) > 0.0001;

        $fd = FixedDeposit::create([
            'fd_no' => $this->numbers->next('fd'), 'member_id' => $m->id, 'fd_product_id' => $p->id, 'principal' => $amount,
            'term_months' => $term, 'rate' => $rate, 'rate_overridden' => $override, 'start_date' => business_date(),
            'maturity_date' => business_date()->addMonthsNoOverflow($term), 'maturity_instruction' => $d['maturity_instruction'] ?? $p->default_maturity_instruction,
            'status' => 'pending', 'funding_account_id' => $d['funding_account_id'] ?? null, 'created_by' => staff_id(),
        ]);
        if ($override) {
            app(ApprovalService::class)->submit('fd_rate_override', "FD {$fd->fd_no} rate override {$matrix}% -> {$rate}%", ['fd_id' => $fd->id, 'member_id' => $m->id], $amount, $fd);
        } elseif (($d['funding'] ?? 'fosa') === 'fosa') {
            $this->fundFromSavings($fd);
        }

        return $fd->fresh();
    }

    public function fundFromSavings(FixedDeposit $fd): void
    {
        $acc = $fd->funding_account_id ? Account::find($fd->funding_account_id) : $fd->member->account('savings');
        if (! $acc) {
            throw new BusinessException('No funding savings account.');
        }
        $this->accounts->assertCanWithdraw($acc, (float) $fd->principal, 'transfer');
        $this->posting->post(['narration' => "Fund FD {$fd->fd_no}", 'source' => 'system', 'type' => 'FD-BOOK', 'lines' => [
            ['gl' => $acc->glAccountId(), 'debit' => $fd->principal, 'account_id' => $acc->id, 'member_id' => $fd->member_id],
            ['gl' => $fd->product->gl_account_id, 'credit' => $fd->principal, 'member_id' => $fd->member_id, 'narration' => "FD {$fd->fd_no}"],
        ]]);
        $this->activate($fd);
    }

    public function fundFromMpesa(FixedDeposit $fd, MpesaTransaction $tx): void
    {
        $j = $this->posting->post(['narration' => "Fund FD {$fd->fd_no} via M-Pesa {$tx->trans_id}", 'source' => 'mpesa', 'type' => 'FD-BOOK', 'channel' => 'mpesa', 'reference' => $tx->trans_id, 'lines' => [
            ['gl' => '@mpesa_paybill', 'debit' => $tx->amount],
            ['gl' => $fd->product->gl_account_id, 'credit' => $tx->amount, 'member_id' => $fd->member_id],
        ]]);
        $tx->update(['status' => 'posted', 'member_id' => $fd->member_id, 'journal_id' => $j->id, 'resolved_target' => $fd->fd_no]);
        $fd->update(['principal' => $tx->amount]);
        $this->activate($fd);
    }

    protected function activate(FixedDeposit $fd): void
    {
        $fd->update(['status' => 'active', 'start_date' => business_date(), 'maturity_date' => business_date()->addMonthsNoOverflow($fd->term_months)]);
        $this->sms->notify($fd->member, 'fd_booked', ['Amount' => $fd->principal, 'Ref' => $fd->fd_no, 'Rate' => $fd->rate, 'DueDate' => $fd->maturity_date->format('d/m/Y')]);
    }

    /** Daily accrual (EOD). */
    public function accrue(FixedDeposit $fd): float
    {
        $daily = money4((float) $fd->principal * (float) $fd->rate / 100 / 365);
        $fd->increment('accrued_interest', $daily);

        return $daily;
    }

    public function mature(FixedDeposit $fd): void
    {
        DB::transaction(function () use ($fd) {
            $p = $fd->product;
            $interest = money((float) $fd->principal * (float) $fd->rate / 100 * $fd->term_months / 12);
            $this->payout($fd, $interest, 'Maturity');
            $fd->update(['status' => 'matured', 'interest_paid' => $interest]);
            if (in_array($fd->maturity_instruction, ['rollover_principal', 'rollover_all'])) {
                $wht = money($interest * (float) $p->wht_rate / 100);
                $new = FixedDeposit::create([
                    'fd_no' => $this->numbers->next('fd'), 'member_id' => $fd->member_id, 'fd_product_id' => $p->id,
                    'principal' => $fd->maturity_instruction === 'rollover_all' ? money($fd->principal + $interest - $wht) : $fd->principal,
                    'term_months' => $fd->term_months, 'rate' => $this->rateFor($p, $fd->term_months, (float) $fd->principal),
                    'start_date' => business_date(), 'maturity_date' => business_date()->addMonthsNoOverflow($fd->term_months),
                    'maturity_instruction' => $fd->maturity_instruction, 'status' => 'active', 'rollover_of_id' => $fd->id,
                ]);
                if ($fd->maturity_instruction === 'rollover_all') {
                    $this->posting->post(['narration' => "Rollover {$fd->fd_no} -> {$new->fd_no}", 'source' => 'eod', 'type' => 'FD-ROLL', 'lines' => [
                        ['gl' => '@member_refunds_payable', 'debit' => money($interest - $wht), 'member_id' => $fd->member_id],
                        ['gl' => $p->gl_account_id, 'credit' => money($interest - $wht), 'member_id' => $fd->member_id],
                    ]]);
                }
            }
        });
    }

    /** Premature break: interest at the reduced (savings) rate, approved by the manager. */
    public function breakDeposit(FixedDeposit $fd): void
    {
        DB::transaction(function () use ($fd) {
            $p = $fd->product;
            if (! $p->allow_premature) {
                throw new BusinessException('Premature withdrawal is not allowed on this product.');
            }
            $days = $fd->start_date->diffInDays(business_date());
            $rate = $p->premature_penalty === 'savings_rate' ? (float) $p->premature_rate : (float) $fd->rate;
            $interest = money((float) $fd->principal * $rate / 100 * $days / 365);
            $this->payout($fd, $interest, 'Premature break', forceFosa: true);
            $fd->update(['status' => 'broken', 'interest_paid' => $interest]);
        });
    }

    protected function payout(FixedDeposit $fd, float $interest, string $why, bool $forceFosa = false): void
    {
        $p = $fd->product;
        $wht = money($interest * (float) $p->wht_rate / 100);
        $rolloverPrincipal = ! $forceFosa && in_array($fd->maturity_instruction, ['rollover_principal', 'rollover_all']);
        $sav = $fd->member->account('savings');
        $toGl = (! $forceFosa && in_array($fd->maturity_instruction, ['pay_mpesa', 'pay_bank'])) || ! $sav ? '@member_refunds_payable' : $sav->glAccountId();
        $toAcc = $toGl === '@member_refunds_payable' ? null : $sav?->id;
        $lines = [
            ['gl' => $p->interest_expense_gl_id ?? '@interest_on_deposits_expense', 'debit' => $interest, 'member_id' => $fd->member_id, 'narration' => "FD interest {$fd->fd_no}"],
            ['gl' => $p->wht_payable_gl_id ?? '@wht_payable', 'credit' => $wht, 'member_id' => $fd->member_id, 'narration' => 'WHT on FD interest'],
        ];
        if ($rolloverPrincipal) {
            // principal stays invested in the new FD; interest net of WHT is paid out (or rolled for rollover_all)
            $lines[] = ['gl' => $fd->maturity_instruction === 'rollover_all' ? '@member_refunds_payable' : $toGl, 'credit' => money($interest - $wht), 'account_id' => $fd->maturity_instruction === 'rollover_all' ? null : $toAcc, 'member_id' => $fd->member_id];
        } else {
            $lines[] = ['gl' => $p->gl_account_id, 'debit' => $fd->principal, 'member_id' => $fd->member_id, 'narration' => "FD principal {$fd->fd_no}"];
            $lines[] = ['gl' => $toGl, 'credit' => money($fd->principal + $interest - $wht), 'account_id' => $toAcc, 'member_id' => $fd->member_id, 'narration' => "{$why} FD {$fd->fd_no}"];
        }
        $this->posting->post(['narration' => "{$why} of FD {$fd->fd_no}", 'source' => 'eod', 'type' => 'FD-MAT', 'lines' => $lines]);
        $fd->update(['wht_deducted' => $wht, 'accrued_interest' => 0]);
        if (! $rolloverPrincipal && ! $toAcc && $fd->maturity_instruction === 'pay_mpesa') {
            app(MpesaService::class)->requestB2c(['originator_type' => 'refund_fd', 'originator_id' => $fd->id, 'member' => $fd->member, 'amount' => money($fd->principal + $interest - $wht)]);
        }
        $this->sms->notify($fd->member, 'fd_matured', ['Ref' => $fd->fd_no, 'Amount' => money($interest - $wht), 'Tax' => $wht]);
    }
}

