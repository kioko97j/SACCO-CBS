<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\FinancialPeriod;
use App\Models\GlAccount;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The General Ledger posting engine (Module 2).
 *
 * Every financial event is posted as one balanced journal inside a single DB
 * transaction: GL lines + member sub-ledger (account_transactions) are updated
 * atomically, so member sub-ledgers always reconcile to their control accounts.
 *
 * Line format:
 *  ['gl' => id|code|'@system_key', 'debit' => x, 'credit' => y, 'account_id' => ?, 'member_id' => ?,
 *   'loan_id' => ?, 'narration' => ?, 'allow_negative' => bool]
 */
class PostingService
{
    public function __construct(protected NumberingService $numbers) {}

    /** Resolve a GL id from id, code, or '@key' (system GL mapping setting gl.key). */
    public static function glId(int|string|null $gl): int
    {
        if (is_int($gl) || (is_string($gl) && ctype_digit($gl) && GlAccount::whereKey((int) $gl)->exists())) {
            return (int) $gl;
        }
        if (is_string($gl) && str_starts_with($gl, '@')) {
            $id = setting('gl.'.substr($gl, 1));
            if (! $id) {
                throw new BusinessException("System GL mapping 'gl.".substr($gl, 1)."' is not configured (GL Setup > System GL Mapping).");
            }

            return (int) $id;
        }
        $id = GlAccount::where('code', $gl)->value('id');
        if (! $id) {
            throw new BusinessException("GL account '{$gl}' not found.");
        }

        return (int) $id;
    }

    public function assertPeriodOpen(Carbon|string $date): void
    {
        $d = Carbon::parse($date);
        $p = FinancialPeriod::where('year', $d->year)->where('month', $d->month)->first();
        if ($p && $p->status === 'closed') {
            throw new BusinessException("Accounting period {$d->format('M Y')} is closed. No further postings are possible.");
        }
    }

    public function post(array $data): Journal
    {
        return DB::transaction(function () use ($data) {
            $date = Carbon::parse($data['date'] ?? business_date());
            $this->assertPeriodOpen($date);

            $lines = [];
            $dr = 0;
            $cr = 0;
            foreach ($data['lines'] as $l) {
                $debit = money($l['debit'] ?? 0);
                $credit = money($l['credit'] ?? 0);
                if ($debit == 0 && $credit == 0) {
                    continue;
                }
                // normalise negative amounts to the opposite side
                if ($debit < 0) {
                    [$credit, $debit] = [$credit - $debit, 0];
                }
                if ($credit < 0) {
                    [$debit, $credit] = [$debit - $credit, 0];
                }
                $l['gl_account_id'] = self::glId($l['gl'] ?? $l['gl_account_id']);
                $l['debit'] = $debit;
                $l['credit'] = $credit;
                $dr += $debit;
                $cr += $credit;
                $lines[] = $l;
            }
            if (! $lines) {
                throw new BusinessException('Journal has no amounts to post.');
            }
            if (abs($dr - $cr) > 0.004) {
                throw new BusinessException(sprintf('Journal is not balanced (Dr %.2f / Cr %.2f).', $dr, $cr));
            }

            $journal = Journal::create([
                'journal_no' => $this->numbers->next('journal'),
                'transaction_date' => $date->toDateString(),
                'value_date' => $data['value_date'] ?? $date->toDateString(),
                'narration' => substr($data['narration'], 0, 250),
                'source' => $data['source'] ?? 'system',
                'transaction_type' => $data['type'] ?? null,
                'reference' => $data['reference'] ?? null,
                'channel' => $data['channel'] ?? null,
                'status' => 'posted',
                'branch_id' => $data['branch_id'] ?? auth()->user()?->branch_id,
                'maker_id' => $data['maker_id'] ?? staff_id(),
                'checker_id' => $data['checker_id'] ?? null,
                'reversal_of_id' => $data['reversal_of_id'] ?? null,
                'attachments' => $data['attachments'] ?? null,
                'total' => $dr,
            ]);

            foreach ($lines as $l) {
                JournalLine::create([
                    'journal_id' => $journal->id,
                    'gl_account_id' => $l['gl_account_id'],
                    'debit' => $l['debit'],
                    'credit' => $l['credit'],
                    'member_id' => $l['member_id'] ?? null,
                    'account_id' => $l['account_id'] ?? null,
                    'loan_id' => $l['loan_id'] ?? null,
                    'cost_centre_id' => $l['cost_centre_id'] ?? null,
                    'branch_id' => $l['branch_id'] ?? $journal->branch_id,
                    'narration' => $l['narration'] ?? null,
                ]);

                if (! empty($l['account_id'])) {
                    $this->postToAccount($journal, $l);
                }
            }

            return $journal;
        });
    }

    /** Member sub-ledger posting: shares/deposits/savings are credit-normal liabilities/equity. */
    protected function postToAccount(Journal $journal, array $l): void
    {
        $acc = Account::whereKey($l['account_id'])->lockForUpdate()->firstOrFail();
        if ($acc->status === 'closed') {
            throw new BusinessException("Account {$acc->account_no} is closed.");
        }
        $new = money($acc->balance + $l['credit'] - $l['debit']);
        if ($new < 0 && empty($l['allow_negative'])) {
            throw new BusinessException("Insufficient balance in account {$acc->account_no}.");
        }
        $acc->balance = $new;
        $acc->last_transaction_at = now();
        if ($acc->status === 'pending' && $l['credit'] > 0) {
            $acc->status = 'active';
        }
        $acc->saveQuietly();

        AccountTransaction::create([
            'account_id' => $acc->id,
            'journal_id' => $journal->id,
            'transaction_date' => $journal->transaction_date,
            'transaction_type' => $journal->transaction_type,
            'description' => $l['narration'] ?? $journal->narration,
            'debit' => $l['debit'],
            'credit' => $l['credit'],
            'balance_after' => $new,
            'channel' => $journal->channel,
            'reference' => $journal->reference,
        ]);
    }

    /** Reverse a posted journal with an equal and opposite entry (sub-ledgers and loans included). */
    public function reverse(Journal $journal, string $reason): Journal
    {
        if ($journal->status !== 'posted' || $journal->reversed_by_id) {
            throw new BusinessException('Only posted, un-reversed journals can be reversed.');
        }

        return DB::transaction(function () use ($journal, $reason) {
            $lines = $journal->lines->map(fn ($l) => [
                'gl' => $l->gl_account_id,
                'debit' => $l->credit,
                'credit' => $l->debit,
                'account_id' => $l->account_id,
                'member_id' => $l->member_id,
                'loan_id' => $l->loan_id,
                'narration' => 'Reversal: '.($l->narration ?? $journal->narration),
                'allow_negative' => true,
            ])->all();

            $rev = $this->post([
                'narration' => "Reversal of {$journal->journal_no}: {$reason}",
                'source' => $journal->source,
                'type' => 'REVERSAL',
                'reference' => $journal->reference,
                'channel' => $journal->channel,
                'reversal_of_id' => $journal->id,
                'lines' => $lines,
            ]);

            // Reverse loan sub-ledger effects
            foreach (LoanTransaction::where('journal_id', $journal->id)->get() as $lt) {
                $loan = Loan::lockForUpdate()->find($lt->loan_id);
                $sign = in_array($lt->type, ['disbursement', 'interest', 'penalty', 'insurance', 'charge']) ? -1 : 1;
                $loan->principal_balance = money($loan->principal_balance + $sign * $lt->principal);
                $loan->interest_balance = money($loan->interest_balance + $sign * $lt->interest);
                $loan->penalty_balance = money($loan->penalty_balance + $sign * $lt->penalty);
                $loan->insurance_balance = money($loan->insurance_balance + $sign * $lt->insurance);
                if ($loan->status === 'closed' && $loan->totalOutstanding() > 0) {
                    $loan->status = 'disbursed';
                    $loan->closed_date = null;
                }
                $loan->save();
                LoanTransaction::create([
                    'loan_id' => $loan->id, 'journal_id' => $rev->id, 'transaction_date' => $rev->transaction_date,
                    'type' => 'reversal', 'description' => "Reversal of {$lt->description}", 'amount' => -$lt->amount,
                    'principal' => -$lt->principal, 'interest' => -$lt->interest, 'penalty' => -$lt->penalty, 'insurance' => -$lt->insurance,
                    'balance_after' => $loan->principal_balance,
                ]);
                app(LoanService::class)->reallocateSchedule($loan);
            }

            $journal->update(['status' => 'reversed', 'reversed_by_id' => $rev->id]);

            return $rev;
        });
    }

    /** GL balance (debit-positive) up to a date. */
    public static function glBalance(int $glId, ?string $to = null, ?string $from = null): float
    {
        $q = JournalLine::query()->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->where('journal_lines.gl_account_id', $glId)->where('journals.status', '!=', 'pending');
        if ($to) {
            $q->where('journals.transaction_date', '<=', $to);
        }
        if ($from) {
            $q->where('journals.transaction_date', '>=', $from);
        }

        return money($q->sum(DB::raw('journal_lines.debit - journal_lines.credit')));
    }
}
