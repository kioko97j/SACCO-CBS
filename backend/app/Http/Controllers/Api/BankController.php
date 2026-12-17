<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Member;
use App\Models\OutboundPayment;
use App\Services\BankService;
use Illuminate\Http\Request;

/** Module 12 Operations: statement import and auto-allocation, bank suspense, reconciliation, outbound payments. */
class BankController extends Controller
{
    public function __construct(protected BankService $svc) {}

    public function lines(Request $r)
    {
        $q = BankStatementLine::with('member:id,member_no,first_name,last_name')->orderByDesc('transaction_date')->orderByDesc('id')
            ->when($r->query('bank_account_id'), fn ($q, $v) => $q->where('bank_account_id', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['reference', 'narration']);
    }

    /** CSV import using the bank account's column mapping (defaults: date, reference, narration, debit, credit, balance). */
    public function import(Request $r)
    {
        $d = $r->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'file' => 'nullable|file|mimes:csv,txt|max:20480', 'rows' => 'nullable|array']);
        $bank = BankAccount::findOrFail($d['bank_account_id']);
        $rows = $d['rows'] ?? [];
        if ($r->hasFile('file')) {
            $map = array_change_key_case((array) ($bank->column_mapping ?? []));
            $fh = fopen($r->file('file')->getRealPath(), 'r');
            $head = array_map(fn ($h) => strtolower(trim($h)), fgetcsv($fh) ?: []);
            $col = fn (string $k) => array_search(strtolower($map[$k] ?? $k), $head, true);
            $num = fn ($v) => (float) str_replace([',', ' '], '', (string) $v);
            while (($line = fgetcsv($fh)) !== false) {
                $get = fn ($k) => ($i = $col($k)) !== false ? ($line[$i] ?? null) : null;
                if (! $get('date')) {
                    continue;
                }
                $rows[] = ['date' => date('Y-m-d', strtotime(str_replace('/', '-', $get('date')))), 'reference' => $get('reference'), 'narration' => $get('narration'),
                    'debit' => abs($num($get('debit'))), 'credit' => abs($num($get('credit'))), 'balance' => $get('balance') !== null ? $num($get('balance')) : null];
            }
            fclose($fh);
        }
        if (! $rows) {
            throw new BusinessException('No statement rows found. Check the column mapping in Bank Accounts setup.');
        }
        $stats = $this->svc->import($bank, $rows);

        return $this->ok("Imported {$stats['imported']} lines: {$stats['allocated']} allocated to members, {$stats['matched']} matched, {$stats['suspense']} to suspense, {$stats['duplicates']} duplicates skipped.", ['stats' => $stats]);
    }

    public function allocate(Request $r, BankStatementLine $line)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'target' => 'required|in:share,deposit,savings,account,loan,registration,default', 'target_id' => 'nullable|integer']);
        if ($line->status !== 'suspense') {
            throw new BusinessException('Only suspense lines can be allocated.');
        }
        $this->approvals()->submit('bank_suspense_allocation', "Allocate bank credit {$line->reference} KES ".number_format($line->credit, 2).' to '.Member::find($d['member_id'])->member_no,
            ['line_id' => $line->id] + $d, (float) $line->credit, $line);

        return $this->ok('Allocation submitted for approval.');
    }

    public function reconciliations(Request $r)
    {
        return $this->paginate(BankReconciliation::with('bankAccount:id,bank_name,account_no')->orderByDesc('id'), $r, ['status']);
    }

    public function reconcile(Request $r)
    {
        $d = $r->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'statement_date' => 'required|date', 'statement_balance' => 'required|numeric']);
        $rec = $this->svc->reconcile(BankAccount::findOrFail($d['bank_account_id']), $d['statement_date'], (float) $d['statement_balance']);

        return response()->json($rec, 201);
    }

    public function showReconciliation(BankReconciliation $rec)
    {
        return response()->json($rec->load('bankAccount'));
    }

    public function submitReconciliation(BankReconciliation $rec)
    {
        if ($rec->status !== 'draft') {
            throw new BusinessException('Already submitted.');
        }
        $rec->update(['status' => 'pending_approval']);
        $this->approvals()->submit('bank_reconciliation', "Bank reconciliation {$rec->bankAccount->bank_name} {$rec->statement_date} (difference KES ".number_format($rec->difference, 2).')', ['reconciliation_id' => $rec->id], 0, $rec);

        return $this->ok('Reconciliation submitted for review.');
    }

    public function outbound(Request $r)
    {
        return $this->paginate(OutboundPayment::orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v)), $r, ['reference', 'beneficiary_name', 'batch_no']);
    }

    /** Bulk payment file (EFT/RTGS) for pending outbound payments of one bank account. */
    public function exportBatch(Request $r)
    {
        $d = $r->validate(['bank_account_id' => 'required|exists:bank_accounts,id']);
        $batch = 'BATCH'.now()->format('YmdHis');
        $rows = OutboundPayment::where('bank_account_id', $d['bank_account_id'])->where('status', 'pending')->get();
        if ($rows->isEmpty()) {
            throw new BusinessException('No pending payments.');
        }
        OutboundPayment::whereIn('id', $rows->pluck('id'))->update(['status' => 'batched', 'batch_no' => $batch]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['reference', 'beneficiary_name', 'beneficiary_bank', 'beneficiary_account', 'amount', 'purpose']);
            foreach ($rows as $p) {
                fputcsv($out, [$p->reference, $p->beneficiary_name, $p->beneficiary_bank, $p->beneficiary_account, number_format($p->amount, 2, '.', ''), $p->purpose]);
            }
            fclose($out);
        }, "{$batch}.csv", ['Content-Type' => 'text/csv']);
    }

    public function markOutbound(Request $r, OutboundPayment $payment)
    {
        $payment->update($r->validate(['status' => 'required|in:paid,failed']));

        return $this->ok('Payment updated');
    }
}
