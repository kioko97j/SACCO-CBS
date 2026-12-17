<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\JournalLine;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** Module 12: Bank integration and reconciliation. */
class BankService
{
    public function __construct(protected PostingService $posting, protected AccountService $accounts, protected MpesaService $mpesa) {}

    /** Import statement rows: [date, reference, narration, debit, credit, balance]; inflows with a valid reference auto-allocate. */
    public function import(BankAccount $bank, array $rows, string $source = 'import'): array
    {
        $stats = ['imported' => 0, 'allocated' => 0, 'suspense' => 0, 'matched' => 0, 'duplicates' => 0];
        foreach ($rows as $r) {
            $dup = BankStatementLine::where('bank_account_id', $bank->id)->where('transaction_date', $r['date'])->where('reference', $r['reference'] ?? null)
                ->where('credit', money($r['credit'] ?? 0))->where('debit', money($r['debit'] ?? 0))->exists();
            if ($dup && ! empty($r['reference'])) {
                $stats['duplicates']++;

                continue;
            }
            $line = BankStatementLine::create(['bank_account_id' => $bank->id, 'transaction_date' => $r['date'], 'reference' => $r['reference'] ?? null,
                'narration' => $r['narration'] ?? null, 'debit' => money($r['debit'] ?? 0), 'credit' => money($r['credit'] ?? 0),
                'balance' => isset($r['balance']) && $r['balance'] !== '' ? $r['balance'] : null, 'source' => $source]);
            $stats['imported']++;
            if ($this->autoMatch($bank, $line)) {
                $stats['matched']++;
            } elseif ($line->credit > 0 && setting('bank.auto_allocate_member_deposits', true)) {
                $res = $this->tryAllocate($bank, $line);
                $stats[$res]++;
            }
        }

        return $stats;
    }

    /** Match a statement line to an existing GL posting on reference / amount within the date window. */
    public function autoMatch(BankAccount $bank, BankStatementLine $line): bool
    {
        $amount = $line->credit > 0 ? $line->credit : $line->debit;
        $side = $line->credit > 0 ? 'debit' : 'credit'; // bank inflow = GL debit
        $q = JournalLine::query()->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->where('journal_lines.gl_account_id', $bank->gl_account_id)->where("journal_lines.{$side}", '>=', $amount - (float) $bank->match_tolerance)
            ->where("journal_lines.{$side}", '<=', $amount + (float) $bank->match_tolerance)->where('journals.status', 'posted')
            ->whereBetween('journals.transaction_date', [$line->transaction_date->copy()->subDays($bank->match_date_window), $line->transaction_date->copy()->addDays($bank->match_date_window)])
            ->whereNotIn('journals.id', BankStatementLine::whereNotNull('journal_id')->pluck('journal_id'))
            ->select('journals.id', 'journals.reference');
        $cand = $line->reference ? (clone $q)->where('journals.reference', $line->reference)->first() : null;
        $cand ??= $q->first();
        if ($cand) {
            $line->update(['status' => 'matched', 'journal_id' => $cand->id]);

            return true;
        }

        return false;
    }

    /** Parse member/account reference from narration (same codes as M-Pesa). */
    public function tryAllocate(BankAccount $bank, BankStatementLine $line): string
    {
        $candidates = array_filter(array_merge([$line->reference], preg_split('/[\s,;:\/]+/', (string) $line->narration)));
        foreach ($candidates as $c) {
            $r = $this->mpesa->resolveReference($c);
            if ($r && strlen($c) >= 4) {
                $j = $this->accounts->receive(['member' => $r['member'], 'target' => $r['target'], 'target_id' => $r['target_id'], 'amount' => (float) $line->credit,
                    'debit_gl' => $bank->gl_account_id, 'channel' => 'bank', 'source' => 'bank', 'type' => 'DEP-BANK', 'reference' => $line->reference,
                    'narration' => "Bank deposit {$bank->bank_name} {$line->reference}"]);
                $line->update(['status' => 'allocated', 'journal_id' => $j->id, 'member_id' => $r['member']->id, 'resolved_target' => $r['label']]);

                return 'allocated';
            }
        }
        $j = $this->posting->post(['narration' => "Unidentified bank receipt {$line->reference} {$line->narration}", 'source' => 'bank', 'type' => 'BANK-SUSP', 'reference' => $line->reference, 'lines' => [
            ['gl' => $bank->gl_account_id, 'debit' => $line->credit], ['gl' => '@bank_suspense', 'credit' => $line->credit]]]);
        $line->update(['status' => 'suspense', 'journal_id' => $j->id]);

        return 'suspense';
    }

    public function allocateSuspense(BankStatementLine $line, Member $m, string $target, ?int $targetId): void
    {
        if ($line->status !== 'suspense') {
            throw new BusinessException('Line is not in bank suspense.');
        }
        $j = $this->accounts->receive(['member' => $m, 'target' => $target, 'target_id' => $targetId, 'amount' => (float) $line->credit, 'debit_gl' => '@bank_suspense',
            'channel' => 'bank', 'source' => 'bank', 'type' => 'SUSP-ALLOC', 'reference' => $line->reference, 'narration' => "Bank suspense allocation {$line->reference}"]);
        $line->update(['status' => 'allocated', 'member_id' => $m->id, 'resolved_target' => $target, 'journal_id' => $j->id]);
    }

    /** Reconciliation statement: unpresented payments, uncredited deposits, bank-only items. */
    public function reconcile(BankAccount $bank, string $date, float $statementBalance): BankReconciliation
    {
        return DB::transaction(function () use ($bank, $date, $statementBalance) {
            $gl = PostingService::glBalance($bank->gl_account_id, $date);
            $matched = BankStatementLine::whereNotNull('journal_id')->pluck('journal_id')->all();
            $bookOnly = JournalLine::query()->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('journal_lines.gl_account_id', $bank->gl_account_id)
                ->where('journals.transaction_date', '<=', $date)->where('journals.status', 'posted')->whereNotIn('journals.id', $matched)
                ->get(['journals.journal_no', 'journals.transaction_date', 'journals.narration', 'journal_lines.debit', 'journal_lines.credit']);
            $bankOnly = BankStatementLine::where('bank_account_id', $bank->id)->where('status', 'unmatched')->where('transaction_date', '<=', $date)->get();
            $unpresented = $bookOnly->where('credit', '>', 0)->values();
            $uncredited = $bookOnly->where('debit', '>', 0)->values();
            $adjusted = $statementBalance - $unpresented->sum('credit') + $uncredited->sum('debit');
            $bankOnlyNet = $bankOnly->sum('credit') - $bankOnly->sum('debit');
            $diff = money($adjusted - $bankOnlyNet - $gl);

            return BankReconciliation::create(['bank_account_id' => $bank->id, 'statement_date' => $date, 'statement_balance' => $statementBalance, 'gl_balance' => $gl,
                'items' => ['unpresented_payments' => $unpresented, 'uncredited_deposits' => $uncredited, 'bank_only' => $bankOnly], 'difference' => $diff,
                'status' => 'draft', 'prepared_by' => staff_id()]);
        });
    }
}
