<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CashTransfer;
use App\Models\Member;
use App\Models\TellerTransaction;
use App\Models\Till;
use App\Models\TillSession;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Support\Facades\DB;

/** Module 13: Teller and cash management (tills, vaults, counts by denomination). */
class TellerService
{
    public function __construct(protected PostingService $posting, protected AccountService $accounts, protected NumberingService $numbers, protected ApprovalService $approvals) {}

    public static function denominationTotal(?array $d): float
    {
        return money(collect($d ?? [])->sum(fn ($qty, $den) => (float) $den * (int) $qty));
    }

    public function myTill(User $u): Till
    {
        $till = Till::where('user_id', $u->id)->first() ?? throw new BusinessException('You are not assigned a till.');

        return $till;
    }

    public function openTill(Till $till, User $u, array $denoms): TillSession
    {
        return DB::transaction(function () use ($till, $u, $denoms) {
            if ($till->status === 'open') {
                throw new BusinessException('Till is already open.');
            }
            if ($till->status === 'locked' && $till->business_date?->isSameDay(business_date())) {
                throw new BusinessException('Till was closed for today and is locked until the next business day.');
            }
            $amount = self::denominationTotal($denoms);
            $vault = Vault::where('branch_id', $till->branch_id)->firstOrFail();
            if ($amount > 0) {
                $j = $this->posting->post(['narration' => "Opening cash {$till->code} from vault", 'source' => 'teller', 'type' => 'TILL-OPEN', 'lines' => [
                    ['gl' => $till->gl_account_id, 'debit' => $amount], ['gl' => $vault->gl_account_id, 'credit' => $amount],
                ]]);
                $vault->decrement('balance', $amount);
                $till->increment('balance', $amount);
            }
            $till->update(['status' => 'open', 'business_date' => business_date()]);

            return TillSession::create(['till_id' => $till->id, 'user_id' => $u->id, 'business_date' => business_date(), 'opening_balance' => $till->balance,
                'opening_denominations' => $denoms, 'status' => 'open', 'journal_id' => $j->id ?? null]);
        });
    }

    protected function assertOpen(Till $till): void
    {
        if ($till->status !== 'open') {
            throw new BusinessException('Your till is not open.');
        }
    }

    public function deposit(Till $till, User $u, Member $m, array $d): TellerTransaction
    {
        $this->assertOpen($till);
        $amount = money($d['amount']);
        $large = $amount >= (float) setting('teller.large_cash_threshold', 1000000);
        if ($large && empty($d['source_of_funds'])) {
            throw new BusinessException('Source of funds is required for large cash transactions (AML).');
        }
        if (! empty($d['denominations']) && abs(self::denominationTotal($d['denominations']) - $amount) > 0.004) {
            throw new BusinessException('Denominations do not add up to the amount.');
        }

        return DB::transaction(function () use ($till, $u, $m, $d, $amount, $large) {
            $receipt = $this->numbers->next('receipt', $till->branch_id);
            $j = $this->accounts->receive(['member' => $m, 'target' => $d['target'], 'target_id' => $d['target_id'] ?? null, 'amount' => $amount,
                'debit_gl' => $till->gl_account_id, 'channel' => 'cash', 'source' => 'teller', 'type' => 'DEP-CASH', 'reference' => $receipt,
                'narration' => 'Cash deposit'.(! empty($d['depositor_name']) ? ' by '.$d['depositor_name'] : ''), 'branch_id' => $till->branch_id]);
            $till->increment('balance', $amount);

            return TellerTransaction::create(['receipt_no' => $receipt, 'till_id' => $till->id, 'user_id' => $u->id, 'member_id' => $m->id, 'type' => $d['target'] === 'loan' ? 'loan_repayment' : 'deposit',
                'target_type' => $d['target'], 'target_id' => $d['target_id'] ?? null, 'amount' => $amount, 'denominations' => $d['denominations'] ?? null,
                'depositor_name' => $d['depositor_name'] ?? null, 'depositor_id_no' => $d['depositor_id_no'] ?? null, 'source_of_funds' => $d['source_of_funds'] ?? null,
                'large_cash_flag' => $large, 'journal_id' => $j->id, 'business_date' => business_date()]);
        });
    }

    public function withdraw(Till $till, User $u, Account $acc, array $d): TellerTransaction
    {
        $this->assertOpen($till);
        $amount = money($d['amount']);
        $this->accounts->assertCanWithdraw($acc, $amount, 'counter');
        $charge = $this->accounts->withdrawalCharge($acc, $amount, 'counter')['total'];
        if ($amount > (float) $till->balance) {
            throw new BusinessException('Insufficient cash in till. Request cash from the vault.');
        }
        $limit = $u->limitFor('cash_withdrawal');
        $today = (float) TellerTransaction::where('user_id', $u->id)->where('type', 'withdrawal')->where('business_date', business_date())->where('status', 'posted')->sum('amount');
        $overLimit = ($limit['per_transaction'] > 0 && $amount > $limit['per_transaction']) || ($limit['daily'] > 0 && $today + $amount > $limit['daily']);
        $receipt = $this->numbers->next('receipt', $till->branch_id);
        $tx = TellerTransaction::create(['receipt_no' => $receipt, 'till_id' => $till->id, 'user_id' => $u->id, 'member_id' => $acc->member_id, 'type' => 'withdrawal',
            'target_type' => 'account', 'target_id' => $acc->id, 'amount' => $amount, 'charge' => $charge, 'denominations' => $d['denominations'] ?? null,
            'large_cash_flag' => $amount >= (float) setting('teller.large_cash_threshold', 1000000), 'status' => $overLimit ? 'pending_approval' : 'posted', 'business_date' => business_date()]);
        if ($overLimit) {
            $hold = $this->accounts->placeHold($acc, money($amount + $charge), 'teller_withdrawal', $receipt);
            $this->approvals->submit('teller_withdrawal', "Cash withdrawal KES ".number_format($amount)." {$acc->account_no} above teller limit", ['teller_tx_id' => $tx->id, 'hold_id' => $hold->id, 'member_id' => $acc->member_id], $amount, $tx);

            return $tx;
        }
        $this->postWithdrawal($tx);

        return $tx->fresh();
    }

    public function postWithdrawal(TellerTransaction $tx, ?int $holdId = null): void
    {
        DB::transaction(function () use ($tx, $holdId) {
            $till = Till::lockForUpdate()->find($tx->till_id);
            $acc = Account::find($tx->target_id);
            $j = $this->accounts->withdraw($acc, (float) $tx->amount, 'counter', $till->gl_account_id, ['reference' => $tx->receipt_no, 'source' => 'teller', 'hold_id' => $holdId, 'narration' => 'Cash withdrawal']);
            $till->decrement('balance', $tx->amount);
            $tx->update(['status' => 'posted', 'journal_id' => $j->id]);
        });
    }

    /** Treasury cash movement: bank <-> vault, vault <-> till, vault <-> vault. The receiving side confirms. */
    public function requestTransfer(string $fromType, int $fromId, string $toType, int $toId, float $amount, ?array $denoms, User $u, ?string $reference = null): CashTransfer
    {
        $this->endpoint($fromType, $fromId);
        $this->endpoint($toType, $toId);
        if ($denoms && abs(self::denominationTotal($denoms) - $amount) > 0.004) {
            throw new BusinessException('The denomination count ('.number_format(self::denominationTotal($denoms), 2).') does not match the amount.');
        }

        return CashTransfer::create(['from_type' => $fromType, 'from_id' => $fromId, 'to_type' => $toType, 'to_id' => $toId, 'amount' => $amount, 'denominations' => $denoms,
            'reference' => $reference, 'initiated_by' => $u->id]);
    }

    protected function endpoint(string $type, int $id): Vault|Till|BankAccount
    {
        return match ($type) {
            'vault' => Vault::findOrFail($id),
            'till' => Till::findOrFail($id),
            'bank' => BankAccount::findOrFail($id),
            default => throw new BusinessException("Unknown cash point '{$type}'."),
        };
    }

    public function endpointLabel(string $type, int $id): string
    {
        $e = $this->endpoint($type, $id);

        return match ($type) {
            'vault' => 'Treasury: '.$e->name,
            'till' => 'Teller: '.$e->code.($e->user ? ' ('.$e->user->name.')' : ''),
            default => 'Bank: '.$e->bank_name.' '.$e->account_no,
        };
    }

    public function describeTransfer(CashTransfer $t): array
    {
        $kind = ['bank>vault' => 'Bank to Treasury', 'vault>bank' => 'Treasury to Bank', 'vault>till' => 'Treasury to Teller', 'till>vault' => 'Teller to Treasury',
            'vault>vault' => 'Treasury to Treasury', 'till>till' => 'Teller to Teller'][$t->from_type.'>'.$t->to_type] ?? 'Cash transfer';

        return $t->toArray() + ['kind' => $kind, 'from_label' => $this->endpointLabel($t->from_type, $t->from_id), 'to_label' => $this->endpointLabel($t->to_type, $t->to_id),
            'initiated_by_name' => User::find($t->initiated_by)?->name, 'confirmed_by_name' => $t->confirmed_by ? User::find($t->confirmed_by)?->name : null];
    }

    public function rejectTransfer(CashTransfer $t, User $u): void
    {
        if ($t->status !== 'pending') {
            throw new BusinessException('Transfer already processed.');
        }
        $t->update(['status' => 'rejected', 'confirmed_by' => $u->id]);
    }

    public function confirmTransfer(CashTransfer $t, User $u): void
    {
        if ($t->status !== 'pending') {
            throw new BusinessException('Transfer already processed.');
        }
        if ($t->initiated_by === $u->id) {
            throw new BusinessException('The receiving side must confirm (dual control).');
        }
        DB::transaction(function () use ($t, $u) {
            $from = $this->endpoint($t->from_type, $t->from_id);
            $to = $this->endpoint($t->to_type, $t->to_id);
            if ($t->from_type !== 'bank' && (float) $from->balance < (float) $t->amount) {
                throw new BusinessException('Insufficient cash at source.');
            }
            $d = $this->describeTransfer($t);
            $j = $this->posting->post(['narration' => "{$d['kind']}: {$d['from_label']} -> {$d['to_label']}", 'source' => 'teller', 'type' => 'CASH-TRF', 'reference' => $t->reference, 'lines' => [
                ['gl' => $to->gl_account_id, 'debit' => $t->amount], ['gl' => $from->gl_account_id, 'credit' => $t->amount],
            ]]);
            if ($t->from_type !== 'bank') {
                $from->decrement('balance', $t->amount);
            }
            if ($t->to_type !== 'bank') {
                $to->increment('balance', $t->amount);
            }
            $t->update(['status' => 'confirmed', 'confirmed_by' => $u->id, 'journal_id' => $j->id]);
        });
    }

    /** Close: count by denomination, compare with till balance; differences go to shortage/excess for sign-off. */
    public function closeTill(Till $till, User $u, array $denoms, bool $returnToVault = true): TillSession
    {
        return DB::transaction(function () use ($till, $u, $denoms, $returnToVault) {
            $this->assertOpen($till);
            $session = TillSession::where('till_id', $till->id)->where('status', 'open')->latest()->firstOrFail();
            $counted = self::denominationTotal($denoms);
            $expected = (float) $till->balance;
            $diff = money($counted - $expected);
            $session->update(['expected_closing' => $expected, 'counted_closing' => $counted, 'closing_denominations' => $denoms, 'difference' => $diff, 'status' => $diff != 0 ? 'closing' : 'closed']);
            if ($diff != 0) {
                $j = $this->posting->post(['narration' => ($diff < 0 ? 'Till shortage ' : 'Till excess ').$till->code, 'source' => 'teller', 'type' => 'TILL-DIFF', 'lines' => $diff < 0
                    ? [['gl' => '@teller_shortage', 'debit' => -$diff], ['gl' => $till->gl_account_id, 'credit' => -$diff]]
                    : [['gl' => $till->gl_account_id, 'debit' => $diff], ['gl' => '@teller_excess', 'credit' => $diff]]]);
                $till->update(['balance' => $counted]);
                $this->approvals->submit('till_difference', "Till {$till->code} ".($diff < 0 ? 'shortage' : 'excess')." KES ".number_format(abs($diff)), ['session_id' => $session->id, 'journal_id' => $j->id], abs($diff), $session);
            }
            if ($returnToVault && $counted > 0) {
                $vault = Vault::where('branch_id', $till->branch_id)->firstOrFail();
                $this->posting->post(['narration' => "Close till {$till->code}: cash to vault", 'source' => 'teller', 'type' => 'TILL-CLOSE', 'lines' => [
                    ['gl' => $vault->gl_account_id, 'debit' => $counted], ['gl' => $till->gl_account_id, 'credit' => $counted],
                ]]);
                $vault->increment('balance', $counted);
                $till->update(['balance' => 0]);
            }
            $till->update(['status' => 'locked']);

            return $session->fresh();
        });
    }
}
