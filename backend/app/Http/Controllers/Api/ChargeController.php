<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Charge;
use App\Models\ChargeWaiver;
use App\Services\ChargeService;
use Illuminate\Http\Request;

/** Module 16 Operations: fee calculator and charge waivers (maker-checker). */
class ChargeController extends Controller
{
    public function calculate(Request $r, ChargeService $svc)
    {
        $d = $r->validate(['code' => 'required|exists:charges,code', 'amount' => 'required|numeric|min:0']);
        $c = $svc->compute($d['code'], (float) $d['amount']);
        $c['charge'] = $c['charge']?->only(['code', 'name', 'calculation']);

        return response()->json($c);
    }

    public function waivers(Request $r)
    {
        return $this->paginate(ChargeWaiver::with('member:id,member_no,first_name,last_name', 'charge:id,code,name')->orderByDesc('id'), $r, ['reference', 'reason']);
    }

    public function storeWaiver(Request $r)
    {
        $d = $r->validate(['charge_id' => 'required|exists:charges,id', 'member_id' => 'required|exists:members,id', 'reference' => 'nullable|string', 'amount' => 'required|numeric|min:1', 'reason' => 'required|string']);
        $charge = Charge::findOrFail($d['charge_id']);
        if ($charge->waiver_limit !== null && (float) $charge->waiver_limit > 0 && $d['amount'] > (float) $charge->waiver_limit) {
            throw new BusinessException('Amount exceeds the waivable limit of KES '.number_format($charge->waiver_limit));
        }
        $w = ChargeWaiver::create($d + ['status' => 'pending', 'requested_by' => $this->user()->id]);
        $this->approvals()->submit('charge_waiver', "Waive {$charge->name} KES ".number_format($d['amount'], 2).": {$d['reason']}", ['waiver_id' => $w->id, 'member_id' => $d['member_id']], (float) $d['amount'], $w);

        return response()->json(['message' => 'Waiver submitted for approval.', 'waiver' => $w], 201);
    }
}
