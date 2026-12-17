<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\DividendRun;
use App\Services\DividendService;
use Illuminate\Http\Request;

/** Module 15 Operations: simulation, final computation (AGM resolution), posting via approval, payout. */
class DividendController extends Controller
{
    public function __construct(protected DividendService $svc) {}

    public function index()
    {
        return response()->json(DividendRun::orderByDesc('id')->get());
    }

    public function show(Request $r, DividendRun $run)
    {
        $lines = $run->lines()->with('member:id,member_no,first_name,last_name')->orderByDesc('net_amount');

        return response()->json(['run' => $run, 'lines' => $this->paginate($lines, $r, [], 100)]);
    }

    public function compute(Request $r)
    {
        $d = $r->validate(['year' => 'required|integer', 'share_rate' => 'required|numeric|min:0|max:100', 'deposit_rate' => 'required|numeric|min:0|max:100',
            'type' => 'required|in:simulation,final', 'resolution_ref' => 'required_if:type,final|nullable|string']);
        $run = $this->svc->compute($d['year'], (float) $d['share_rate'], (float) $d['deposit_rate'], $d['type'], $d['resolution_ref'] ?? null);

        return response()->json(['message' => ucfirst($d['type'])." computed for {$run->member_count} members.", 'run' => $run], 201);
    }

    public function submit(DividendRun $run)
    {
        if ($run->type !== 'final' || $run->status !== 'computed') {
            throw new BusinessException('Only computed final runs can be submitted for approval.');
        }
        $run->update(['status' => 'pending_approval']);
        $this->approvals()->submit('dividend_final', "Dividend {$run->year}: shares {$run->share_rate}% / deposits {$run->deposit_rate}% net KES ".number_format($run->total_net, 2), ['run_id' => $run->id], (float) $run->total_net, $run);

        return $this->ok('Dividend declaration submitted for approval.');
    }

    public function payout(DividendRun $run)
    {
        $s = $this->svc->payout($run);

        return $this->ok("Payout: {$s['paid']} paid, {$s['queued']} queued to M-Pesa/bank, {$s['failed']} failed.", ['stats' => $s]);
    }

    public function export(DividendRun $run)
    {
        $rows = $run->lines()->with('member:id,member_no,first_name,last_name')->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['member_no', 'name', 'share_balance', 'deposit_balance', 'gross_dividend', 'gross_interest', 'wht', 'deductions', 'net', 'payout', 'status']);
            foreach ($rows as $l) {
                fputcsv($out, [$l->member->member_no, $l->member->full_name, $l->share_balance, $l->deposit_balance, $l->gross_dividend, $l->gross_interest, $l->wht_dividend + $l->wht_interest, $l->deductions, $l->net_amount, $l->payout_option, $l->payout_status]);
            }
            fclose($out);
        }, "dividend_register_{$run->year}.csv", ['Content-Type' => 'text/csv']);
    }
}
