<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\FinancialPeriod;
use App\Models\GlAccount;
use App\Models\Journal;
use App\Models\PaymentVoucher;
use App\Services\NumberingService;
use App\Services\PostingService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Module 2 Operations: journals (maker-checker), reversals, payment vouchers, period close, GL inquiry. */
class GlController extends Controller
{
    public function journals(Request $r)
    {
        $q = Journal::with('maker:id,name', 'checker:id,name')->orderByDesc('id')
            ->when($r->query('from'), fn ($q, $v) => $q->where('transaction_date', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->where('transaction_date', '<=', $v))
            ->when($r->query('source'), fn ($q, $v) => $q->where('source', $v));

        return $this->paginate($q, $r, ['journal_no', 'narration', 'reference']);
    }

    public function showJournal(Journal $journal)
    {
        return response()->json($journal->load('lines.glAccount:id,code,name', 'maker:id,name', 'checker:id,name', 'branch:id,name'));
    }

    /** Manual journal: validated and queued for a checker (maker cannot post). */
    public function storeJournal(Request $r)
    {
        $d = $r->validate([
            'date' => 'required|date', 'narration' => 'required|string|max:250', 'reference' => 'nullable|string|max:60',
            'lines' => 'required|array|min:2', 'lines.*.gl_account_id' => 'required|exists:gl_accounts,id',
            'lines.*.debit' => 'nullable|numeric|min:0', 'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.narration' => 'nullable|string', 'lines.*.cost_centre_id' => 'nullable|exists:cost_centres,id',
        ]);
        app(PostingService::class)->assertPeriodOpen($d['date']);
        $dr = $cr = 0;
        foreach ($d['lines'] as $l) {
            $g = GlAccount::find($l['gl_account_id']);
            if ($g->is_header || ! $g->allow_manual || $g->is_control) {
                throw new BusinessException("GL {$g->code} {$g->name} does not accept manual journals (header/control account).");
            }
            $dr += (float) ($l['debit'] ?? 0);
            $cr += (float) ($l['credit'] ?? 0);
        }
        if (abs($dr - $cr) > 0.004 || $dr <= 0) {
            throw new BusinessException(sprintf('Journal must balance (Dr %.2f / Cr %.2f).', $dr, $cr));
        }
        $limit = $this->user()->limitFor('journal')['per_transaction'];
        $lines = array_map(fn ($l) => ['gl' => (int) $l['gl_account_id'], 'debit' => $l['debit'] ?? 0, 'credit' => $l['credit'] ?? 0, 'narration' => $l['narration'] ?? null, 'cost_centre_id' => $l['cost_centre_id'] ?? null], $d['lines']);
        $req = $this->approvals()->submit('journal', "Journal: {$d['narration']} (KES ".number_format($dr, 2).')',
            ['journal' => ['date' => $d['date'], 'narration' => $d['narration'], 'reference' => $d['reference'] ?? null, 'type' => 'JV', 'lines' => $lines]], $dr);

        return response()->json(['message' => 'Journal submitted for approval.'.($limit > 0 && $dr > $limit ? ' It exceeds your journal limit and will route to a senior approver.' : ''), 'approval_id' => $req->id], 202);
    }

    public function reverseJournal(Request $r, Journal $journal)
    {
        $d = $r->validate(['reason' => 'required|string|min:5']);
        if ($journal->status !== 'posted' || $journal->reversed_by_id) {
            throw new BusinessException('Only posted, un-reversed journals can be reversed.');
        }
        $req = $this->approvals()->submit('reversal', "Reverse {$journal->journal_no}: {$d['reason']}", ['journal_id' => $journal->id, 'reason' => $d['reason']], (float) $journal->total, $journal);

        return response()->json(['message' => 'Reversal submitted for approval.', 'approval_id' => $req->id], 202);
    }

    // ------------------------------------------------------------- Payment vouchers

    public function vouchers(Request $r)
    {
        return $this->paginate(PaymentVoucher::orderByDesc('id'), $r, ['voucher_no', 'payee', 'description']);
    }

    public function storeVoucher(Request $r)
    {
        $d = $r->validate([
            'voucher_date' => 'required|date', 'payee' => 'required|string', 'payee_pin' => 'nullable|string', 'description' => 'required|string',
            'expense_gl_id' => 'required|exists:gl_accounts,id', 'payment_gl_id' => 'required|exists:gl_accounts,id', 'amount' => 'required|numeric|min:1', 'wht_rate' => 'nullable|numeric|min:0|max:30',
        ]);
        $wht = money($d['amount'] * ($d['wht_rate'] ?? 0) / 100);
        $v = PaymentVoucher::create($d + ['voucher_no' => app(NumberingService::class)->next('voucher'), 'wht_amount' => $wht, 'net_amount' => money($d['amount'] - $wht), 'status' => 'pending', 'maker_id' => $this->user()->id]);
        $this->approvals()->submit('payment_voucher', "PV {$v->voucher_no} {$v->payee} KES ".number_format($v->amount, 2), ['voucher_id' => $v->id], (float) $v->amount, $v);

        return response()->json(['message' => 'Payment voucher submitted for approval.', 'voucher' => $v], 201);
    }

    // ------------------------------------------------------------- Periods

    public function periods()
    {
        return response()->json(FinancialPeriod::orderByDesc('year')->orderByDesc('month')->get());
    }

    public function closePeriod(FinancialPeriod $period)
    {
        if ($period->status === 'closed') {
            throw new BusinessException('Period already closed.');
        }
        if (Carbon::create($period->year, $period->month)->endOfMonth()->gte(business_date())) {
            throw new BusinessException('Run end-of-day past the end of the month before closing the period.');
        }
        $pending = Journal::where('status', 'pending')->whereYear('transaction_date', $period->year)->whereMonth('transaction_date', $period->month)->count();
        if ($pending) {
            throw new BusinessException("{$pending} journals are still pending in this period.");
        }
        $period->update(['status' => 'closed', 'closed_by' => $this->user()->id, 'closed_at' => now()]);

        return $this->ok("Period {$period->year}-{$period->month} closed.");
    }

    public function reopenPeriod(FinancialPeriod $period)
    {
        $this->authorizePerm('admin.periods.edit');
        $period->update(['status' => 'open']);

        return $this->ok('Period re-opened (audited).');
    }

    /** Year-end: close income and expense accounts to retained earnings. */
    public function closeYear(Request $r)
    {
        $year = (int) $r->validate(['year' => 'required|integer'])['year'];
        if (business_date()->year <= $year) {
            throw new BusinessException('The financial year has not ended yet.');
        }
        $date = "{$year}-12-31";
        [, $by] = app(ReportService::class)->typeTotals($date, "{$year}-01-01");
        $lines = [];
        $net = 0;
        foreach ($by as $x) {
            if (! in_array($x['gl']->type, ['income', 'expense']) || abs($x['amount']) < 0.005) {
                continue;
            }
            // income is credit-normal: debit it to zero; expense debit-normal: credit it
            $lines[] = $x['gl']->type === 'income' ? ['gl' => $x['gl']->id, 'debit' => $x['amount']] : ['gl' => $x['gl']->id, 'credit' => $x['amount']];
            $net += $x['gl']->type === 'income' ? $x['amount'] : -$x['amount'];
        }
        if (! $lines) {
            throw new BusinessException('Nothing to close.');
        }
        $lines[] = $net >= 0 ? ['gl' => '@retained_earnings', 'credit' => $net] : ['gl' => '@retained_earnings', 'debit' => -$net];
        $j = app(PostingService::class)->post(['date' => $date, 'narration' => "Year-end close {$year}", 'source' => 'system', 'type' => 'YEC', 'lines' => $lines]);

        return $this->ok("Year {$year} closed to retained earnings ({$j->journal_no}).");
    }

    // ------------------------------------------------------------- Inquiry

    public function chart(Request $r)
    {
        $date = $r->query('date', business_date()->toDateString());
        $bal = app(ReportService::class)->glBalances($date);
        $rows = GlAccount::orderBy('code')->get()->map(function ($g) use ($bal) {
            $net = (float) ($bal[$g->id]->d ?? 0) - (float) ($bal[$g->id]->c ?? 0);

            return $g->only(['id', 'code', 'name', 'type', 'category', 'parent_id', 'is_header', 'is_control']) + ['balance' => money(in_array($g->type, ['asset', 'expense']) ? $net : -$net)];
        });

        return response()->json($rows);
    }

    public function ledger(Request $r, GlAccount $gl)
    {
        return response()->json(app(ReportService::class)->run('gl_detail', ['gl_account_id' => $gl->id] + $r->only('from', 'to')));
    }
}
