<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Member;
use App\Models\MpesaB2cRequest;
use App\Models\MpesaShortcode;
use App\Models\MpesaStatementLine;
use App\Models\MpesaStkRequest;
use App\Models\MpesaTransaction;
use App\Services\MpesaService;
use Illuminate\Http\Request;

/** Module 11 Operations: receipts, STK Push, suspense, B2C, float and reconciliation. */
class MpesaController extends Controller
{
    public function __construct(protected MpesaService $svc) {}

    public function transactions(Request $r)
    {
        $q = MpesaTransaction::with('member:id,member_no,first_name,last_name')->orderByDesc('id')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v));

        return $this->paginate($q, $r, ['trans_id', 'bill_ref', 'msisdn', 'payer_name']);
    }

    public function show(MpesaTransaction $tx)
    {
        return response()->json($tx->load('member:id,member_no,first_name,last_name', 'journal.lines.glAccount:id,code,name'));
    }

    public function overview()
    {
        $codes = MpesaShortcode::where('is_active', true)->get(['id', 'name', 'type', 'shortcode', 'environment', 'last_balance', 'balance_checked_at', 'urls_registered_at']);

        return response()->json([
            'simulation' => $this->svc->simulation(), 'shortcodes' => $codes, 'float_alert' => (float) setting('mpesa.float_alert_threshold', 100000),
            'today' => ['count' => MpesaTransaction::whereDate('created_at', today())->count(), 'amount' => (float) MpesaTransaction::whereDate('created_at', today())->sum('amount')],
            'suspense' => ['count' => MpesaTransaction::where('status', 'suspense')->count(), 'amount' => (float) MpesaTransaction::where('status', 'suspense')->sum('amount')],
            'b2c_pending' => MpesaB2cRequest::whereIn('status', ['queued', 'sent', 'awaiting_approval', 'pending_confirmation'])->count(),
            'stk_pending' => MpesaStkRequest::where('status', 'pending')->count(),
        ]);
    }

    /** Simulation mode: inject a C2B payment as if Safaricom posted it. */
    public function simulate(Request $r)
    {
        $d = $r->validate(['bill_ref' => 'required|string', 'amount' => 'required|numeric|min:1', 'msisdn' => 'required|string', 'name' => 'nullable|string']);
        $tx = $this->svc->simulateC2b($d['bill_ref'], (float) $d['amount'], $d['msisdn'], $d['name'] ?? 'TEST PAYER');

        return $this->ok("Simulated {$tx->trans_id}: {$tx->status}".($tx->resolved_target ? " -> {$tx->resolved_target}" : ''), ['transaction' => $tx]);
    }

    // ------------------------------------------------------------- STK Push

    public function stkRequests(Request $r)
    {
        return $this->paginate(MpesaStkRequest::with('member:id,member_no,first_name,last_name')->orderByDesc('id'), $r, ['internal_ref', 'phone', 'mpesa_receipt']);
    }

    public function stkPush(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'target' => 'required|in:share,deposit,savings,account,loan,registration,default', 'target_id' => 'nullable|integer',
            'amount' => 'required|numeric|min:1', 'phone' => 'nullable|string']);
        $req = $this->svc->stkPush(Member::findOrFail($d['member_id']), $d['target'], $d['target_id'] ?? null, (float) $d['amount'], $d['phone'] ?? null, 'staff');

        return $this->ok('Payment prompt sent to '.$req->phone.'. The member enters their M-Pesa PIN to complete.', ['request' => $req->fresh()]);
    }

    public function stkQuery(MpesaStkRequest $stk)
    {
        return response()->json(['result' => $this->svc->stkQuery($stk), 'request' => $stk->fresh()]);
    }

    // ------------------------------------------------------------- Suspense

    public function suggestions(MpesaTransaction $tx)
    {
        return response()->json($this->svc->suggestions($tx));
    }

    public function allocate(Request $r, MpesaTransaction $tx)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'target' => 'required|in:share,deposit,savings,account,loan,registration,default', 'target_id' => 'nullable|integer', 'reason' => 'required|string']);
        if ($tx->status !== 'suspense') {
            throw new BusinessException('Only suspense items can be allocated.');
        }
        $tx->update(['notes' => trim($tx->notes."\nAllocation requested: {$d['reason']}")]);
        $this->approvals()->submit('suspense_allocation', "Allocate {$tx->trans_id} KES ".number_format($tx->amount, 2).' to '.Member::find($d['member_id'])->member_no." ({$d['target']})",
            ['mpesa_transaction_id' => $tx->id] + $d, (float) $tx->amount, $tx);

        return $this->ok('Allocation submitted for approval (maker-checker).');
    }

    public function refund(Request $r, MpesaTransaction $tx)
    {
        $d = $r->validate(['method' => 'required|in:reversal,b2c', 'reason' => 'required|string']);
        if ($tx->status !== 'suspense') {
            throw new BusinessException('Only unallocated suspense items can be refunded.');
        }
        $this->approvals()->submit('mpesa_refund', "Refund {$tx->trans_id} KES ".number_format($tx->amount, 2)." to {$tx->msisdn} ({$d['method']}): {$d['reason']}", ['mpesa_transaction_id' => $tx->id, 'method' => $d['method']], (float) $tx->amount, $tx);

        return $this->ok('Refund submitted for approval.');
    }

    // ------------------------------------------------------------- B2C

    public function b2c(Request $r)
    {
        $q = MpesaB2cRequest::with('member:id,member_no,first_name,last_name')->orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['internal_ref', 'phone', 'mpesa_receipt']);
    }

    /** Staff-initiated withdrawal from FOSA savings to the member's registered phone. */
    public function withdraw(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'amount' => 'required|numeric|min:10']);
        $acc = Account::findOrFail($d['account_id']);
        $threshold = (float) setting('mpesa.b2c_approval_threshold', 300000);
        $b = $this->svc->requestB2c(['member' => $acc->member, 'account' => $acc, 'amount' => (float) $d['amount'], 'originator_type' => 'withdrawal', 'remarks' => 'Withdrawal',
            'needs_approval' => $d['amount'] > $threshold]);

        return $this->ok($b->status === 'awaiting_approval' ? 'Payout above threshold: submitted for approval.' : 'Payout sent to M-Pesa.', ['request' => $b->fresh()]);
    }

    public function b2cStatus(MpesaB2cRequest $b2c)
    {
        return response()->json(['result' => $b2c->mpesa_receipt ? $this->svc->transactionStatus($b2c->mpesa_receipt) : ['message' => 'No receipt yet'], 'request' => $b2c->fresh()]);
    }

    // ------------------------------------------------------------- Shortcodes

    public function registerUrls(MpesaShortcode $shortcode)
    {
        return response()->json(['result' => $this->svc->registerUrls($shortcode), 'shortcode' => $shortcode->fresh()]);
    }

    public function balance(MpesaShortcode $shortcode)
    {
        return response()->json(['result' => $this->svc->accountBalance($shortcode), 'shortcode' => $shortcode->fresh()]);
    }

    // ------------------------------------------------------------- Reconciliation

    /** Upload the Safaricom org statement (CSV: Receipt No., Completion Time, Details, Paid In, Withdrawn, Balance). */
    public function uploadStatement(Request $r)
    {
        $d = $r->validate(['shortcode' => 'required|string', 'file' => 'required|file|mimes:csv,txt|max:20480']);
        $fh = fopen($r->file('file')->getRealPath(), 'r');
        $head = null;
        $n = 0;
        while (($row = fgetcsv($fh)) !== false) {
            if (! $head) {
                $norm = array_map(fn ($h) => strtolower(preg_replace('/[^a-z]/i', '', $h)), $row);
                if (in_array('receiptno', $norm)) {
                    $head = $norm;
                }

                continue;
            }
            if (count($row) !== count($head)) {
                continue;
            }
            $x = array_combine($head, $row);
            $receipt = trim($x['receiptno'] ?? '');
            if (! $receipt) {
                continue;
            }
            $num = fn ($v) => (float) str_replace([',', ' '], '', (string) $v);
            $tx = MpesaTransaction::where('trans_id', $receipt)->first();
            $paidIn = $num($x['paidin'] ?? 0);
            $status = $tx ? (abs($tx->amount - $paidIn) < 0.01 || $paidIn == 0 ? 'matched' : 'amount_mismatch') : 'missing_in_cbs';
            MpesaStatementLine::updateOrCreate(['receipt_no' => $receipt], ['shortcode' => $d['shortcode'], 'statement_date' => substr($x['completiontime'] ?? now(), 0, 10),
                'completion_time' => $x['completiontime'] ?? null, 'details' => $x['details'] ?? null, 'paid_in' => $paidIn, 'withdrawn' => abs($num($x['withdrawn'] ?? 0)),
                'balance' => $num($x['balance'] ?? 0), 'match_status' => $status, 'mpesa_transaction_id' => $tx?->id]);
            $n++;
        }
        fclose($fh);

        return $this->ok("{$n} statement lines imported.", ['summary' => MpesaStatementLine::selectRaw('match_status, COUNT(*) n, SUM(paid_in) amount')->groupBy('match_status')->get()]);
    }

    public function reconciliation(Request $r)
    {
        $lines = MpesaStatementLine::orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('match_status', $v));
        $receipts = MpesaStatementLine::pluck('receipt_no');
        $missingInStatement = MpesaTransaction::whereNotIn('trans_id', $receipts)->where('source', '!=', 'simulated')
            ->whereDate('created_at', '<=', business_date()->copy()->subDay())->limit(200)->get(['id', 'trans_id', 'amount', 'created_at', 'status']);

        return response()->json(['lines' => $this->paginate($lines, $r, ['receipt_no', 'details']), 'missing_in_statement' => $missingInStatement,
            'summary' => MpesaStatementLine::selectRaw('match_status, COUNT(*) n, SUM(paid_in) amount')->groupBy('match_status')->get()]);
    }

    /** Recover a payment present on the statement but never received via callback. */
    public function recoverLine(MpesaStatementLine $line)
    {
        if ($line->match_status !== 'missing_in_cbs' || $line->paid_in <= 0) {
            throw new BusinessException('Only missing paid-in lines can be recovered.');
        }
        preg_match('/Acc\.?\s*([\w#-]+)/i', (string) $line->details, $m);
        preg_match('/(2547\d{8}|2541\d{8}|07\d{8})/', (string) $line->details, $p);
        $tx = $this->svc->confirmC2b(['TransactionType' => 'Pay Bill', 'TransID' => $line->receipt_no, 'TransTime' => now()->format('YmdHis'), 'TransAmount' => $line->paid_in,
            'BusinessShortCode' => $line->shortcode, 'BillRefNumber' => $m[1] ?? '', 'MSISDN' => $p[1] ?? '', 'FirstName' => 'STATEMENT', 'LastName' => 'RECOVERY'], 'statement');
        $line->update(['match_status' => 'matched', 'mpesa_transaction_id' => $tx->id]);

        return $this->ok("Recovered {$tx->trans_id}: {$tx->status}");
    }
}
