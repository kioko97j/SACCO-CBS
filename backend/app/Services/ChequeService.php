<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\AccountHold;
use App\Models\BankAccount;
use App\Models\ChequeType;
use App\Models\ExternalCheque;
use App\Models\InhouseCheque;
use App\Models\UnpayReason;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Module 24: cheques.
 *  External: deposit (member credited, amount held as uncleared effects) -> banking -> clearance (hold released) or unpay (credit reversed + charge).
 *  In-house: writing (source debited, cheques payable credited) -> printing (cheque number, bank) -> paid when presented (payable cleared against bank).
 */
class ChequeService
{
    public function __construct(protected PostingService $posting, protected AccountService $accounts, protected ChargeService $charges, protected NumberingService $numbers) {}

    /** Add N working days (skips weekends and public holidays). */
    public static function addWorkingDays(Carbon $from, int $days): Carbon
    {
        $d = $from->copy();
        $holidays = \App\Models\Holiday::pluck('date')->map(fn ($x) => Carbon::parse($x)->format('m-d'))->all();
        while ($days > 0) {
            $d->addDay();
            if (! $d->isWeekend() && ! in_array($d->format('m-d'), $holidays, true)) {
                $days--;
            }
        }

        return $d;
    }

    public function deposit(array $d): ExternalCheque
    {
        $acc = Account::with('member')->findOrFail($d['account_id']);
        if ($acc->status === 'closed') {
            throw new BusinessException("Account {$acc->account_no} is closed.");
        }
        $type = ChequeType::findOrFail($d['cheque_type_id']);
        if (ExternalCheque::where('cheque_no', $d['cheque_no'])->where('drawer_bank', $d['drawer_bank'])->whereIn('status', ['received', 'banked', 'cleared'])->exists()) {
            throw new BusinessException("Cheque {$d['cheque_no']} from {$d['drawer_bank']} has already been deposited.");
        }

        return DB::transaction(function () use ($acc, $type, $d) {
            $amount = money($d['amount']);
            $j = $this->posting->post(['narration' => "Cheque deposit {$d['cheque_no']} {$d['drawer']}", 'source' => 'cheques', 'type' => 'CHQ-DEP', 'reference' => $d['cheque_no'], 'branch_id' => $acc->branch_id, 'lines' => [
                ['gl' => '@cheques_clearing', 'debit' => $amount, 'member_id' => $acc->member_id, 'narration' => "Cheque {$d['cheque_no']} in clearing"],
                ['gl' => $acc->glAccountId(), 'credit' => $amount, 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => "Cheque deposit {$d['cheque_no']} (uncleared)"],
            ]]);
            $hold = $this->accounts->placeHold($acc, $amount, 'Uncleared cheque', $d['cheque_no']);
            $today = business_date();

            return ExternalCheque::create([
                'cheque_no' => $d['cheque_no'], 'cheque_type_id' => $type->id, 'drawer' => $d['drawer'], 'drawer_bank' => $d['drawer_bank'], 'drawer_branch' => $d['drawer_branch'] ?? null,
                'amount' => $amount, 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'received_date' => $today, 'maturity_date' => self::addWorkingDays($today, (int) $type->maturity_days),
                'hold_id' => $hold->id, 'journal_id' => $j->id, 'received_by' => staff_id(), 'reference' => $d['reference'] ?? null,
            ]);
        });
    }

    public function bank(array $ids, BankAccount $bank): int
    {
        return ExternalCheque::whereIn('id', $ids)->where('status', 'received')->update(['status' => 'banked', 'bank_account_id' => $bank->id, 'banked_at' => now(), 'banked_by' => staff_id()]);
    }

    public function clear(ExternalCheque $c): void
    {
        if ($c->status !== 'banked') {
            throw new BusinessException("Cheque {$c->cheque_no} must be banked before it can be cleared.");
        }
        DB::transaction(function () use ($c) {
            $bank = BankAccount::findOrFail($c->bank_account_id);
            $j = $this->posting->post(['narration' => "Cheque {$c->cheque_no} cleared", 'source' => 'cheques', 'type' => 'CHQ-CLR', 'reference' => $c->cheque_no, 'lines' => [
                ['gl' => $bank->gl_account_id, 'debit' => $c->amount, 'narration' => "Cheque {$c->cheque_no} {$c->drawer}"],
                ['gl' => '@cheques_clearing', 'credit' => $c->amount, 'member_id' => $c->member_id],
            ]]);
            $this->accounts->releaseHold(AccountHold::find($c->hold_id));
            $c->update(['status' => 'cleared', 'cleared_at' => now(), 'cleared_by' => staff_id(), 'clear_journal_id' => $j->id]);
        });
    }

    public function unpay(ExternalCheque $c, UnpayReason $reason): void
    {
        if (! in_array($c->status, ['received', 'banked'], true)) {
            throw new BusinessException("Cheque {$c->cheque_no} is {$c->status}; it cannot be unpaid.");
        }
        DB::transaction(function () use ($c, $reason) {
            $this->accounts->releaseHold(AccountHold::find($c->hold_id));
            $acc = Account::findOrFail($c->account_id);
            $fee = $this->charges->compute($reason->charge_code, (float) $c->amount);
            $lines = [
                ['gl' => $acc->glAccountId(), 'debit' => money($c->amount + $fee['total']), 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'allow_negative' => true, 'narration' => "Unpaid cheque {$c->cheque_no}: {$reason->name}"],
                ['gl' => '@cheques_clearing', 'credit' => $c->amount, 'member_id' => $c->member_id],
            ];
            $j = $this->posting->post(['narration' => "Unpaid cheque {$c->cheque_no} ({$reason->name})", 'source' => 'cheques', 'type' => 'CHQ-UNPAID', 'reference' => $c->cheque_no,
                'lines' => array_merge($lines, $this->charges->creditLines($fee, $c->member_id))]);
            $c->update(['status' => 'unpaid', 'unpay_reason_id' => $reason->id, 'cleared_at' => now(), 'cleared_by' => staff_id(), 'clear_journal_id' => $j->id]);
        });
    }

    /** @param array $d source (gl|account), gl_account_id|account_id, amount, payee, reference, cost_centre_id, apply_charges */
    public function write(array $d): InhouseCheque
    {
        return DB::transaction(function () use ($d) {
            $amount = money($d['amount']);
            $no = $this->numbers->next('inhouse_cheque');
            $charge = ['total' => 0];
            if ($d['source'] === 'account') {
                $acc = Account::findOrFail($d['account_id']);
                $charge = ! empty($d['apply_charges']) ? $this->charges->compute('CHQ-WRITE', $amount) : $charge;
                if ($acc->product_type !== 'savings' || $acc->status !== 'active') {
                    throw new BusinessException('Cheques can only be written from an active FOSA savings account.');
                }
                if ($amount + $charge['total'] > (float) $acc->available_balance + 0.004) {
                    throw new BusinessException('Insufficient available balance. Available: KES '.number_format((float) $acc->available_balance, 2));
                }
                $lines = array_merge([
                    ['gl' => $acc->glAccountId(), 'debit' => money($amount + $charge['total']), 'account_id' => $acc->id, 'member_id' => $acc->member_id, 'narration' => "Cheque to {$d['payee']}"],
                    ['gl' => '@inhouse_cheques_payable', 'credit' => $amount, 'member_id' => $acc->member_id, 'narration' => "Cheque {$no} to {$d['payee']}"],
                ], $this->charges->creditLines($charge, $acc->member_id));
            } else {
                $lines = [
                    ['gl' => $d['gl_account_id'], 'debit' => $amount, 'cost_centre_id' => $d['cost_centre_id'] ?? null, 'narration' => "Cheque to {$d['payee']}"],
                    ['gl' => '@inhouse_cheques_payable', 'credit' => $amount, 'narration' => "Cheque {$no} to {$d['payee']}"],
                ];
            }
            $j = $this->posting->post(['narration' => "In-house cheque {$no} to {$d['payee']}", 'source' => 'cheques', 'type' => 'CHQ-WRITE', 'reference' => $d['reference'] ?? $no, 'lines' => $lines]);

            return InhouseCheque::create([
                'voucher_no' => $no, 'source' => $d['source'], 'gl_account_id' => $d['source'] === 'gl' ? $d['gl_account_id'] : null, 'account_id' => $acc->id ?? null, 'member_id' => $acc->member_id ?? null,
                'cost_centre_id' => $d['cost_centre_id'] ?? null, 'amount' => $amount, 'charge' => $charge['total'], 'payee' => $d['payee'], 'reference' => $d['reference'] ?? null,
                'written_by' => staff_id(), 'journal_id' => $j->id,
            ]);
        });
    }

    public function print(InhouseCheque $c, string $chequeNo, BankAccount $bank): InhouseCheque
    {
        if (! in_array($c->status, ['written', 'printed'], true)) {
            throw new BusinessException("Cheque {$c->voucher_no} is {$c->status}.");
        }
        if (InhouseCheque::where('cheque_no', $chequeNo)->where('bank_account_id', $bank->id)->whereKeyNot($c->id)->exists()) {
            throw new BusinessException("Cheque number {$chequeNo} has already been used on this bank account.");
        }
        $c->update(['status' => 'printed', 'cheque_no' => $chequeNo, 'bank_account_id' => $bank->id, 'printed_by' => staff_id(), 'printed_at' => now()]);

        return $c;
    }

    /** The bank has paid the cheque (it appears on the bank statement). */
    public function markPaid(InhouseCheque $c): void
    {
        if ($c->status !== 'printed') {
            throw new BusinessException('Only a printed cheque can be marked as paid.');
        }
        DB::transaction(function () use ($c) {
            $bank = BankAccount::findOrFail($c->bank_account_id);
            $j = $this->posting->post(['narration' => "Cheque {$c->cheque_no} to {$c->payee} paid by bank", 'source' => 'cheques', 'type' => 'CHQ-PAID', 'reference' => $c->cheque_no, 'lines' => [
                ['gl' => '@inhouse_cheques_payable', 'debit' => $c->amount],
                ['gl' => $bank->gl_account_id, 'credit' => $c->amount],
            ]]);
            $c->update(['status' => 'paid', 'paid_journal_id' => $j->id]);
        });
    }

    /** Cancel a written or printed (unpaid) cheque: the original entry is reversed. */
    public function cancel(InhouseCheque $c, string $reason): void
    {
        if (! in_array($c->status, ['written', 'printed'], true)) {
            throw new BusinessException("Cheque {$c->voucher_no} is {$c->status}; it cannot be cancelled.");
        }
        DB::transaction(function () use ($c, $reason) {
            $this->posting->reverse(\App\Models\Journal::findOrFail($c->journal_id), "Cancelled cheque {$c->voucher_no}: {$reason}");
            $c->update(['status' => 'cancelled']);
        });
    }
}
