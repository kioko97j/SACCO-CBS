<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\WithdrawalNotice;
use Illuminate\Http\Request;

/** Module 13: cash withdrawal requests (notice for large withdrawals) that a supervisor authorises or rejects. */
class WithdrawalNoticeController extends Controller
{
    public function index(Request $r)
    {
        $q = WithdrawalNotice::with('member:id,member_no,first_name,last_name', 'account:id,account_no,balance')->latest('id')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('from'), fn ($q, $v) => $q->where('notice_date', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->where('notice_date', '<=', $v));

        return $this->paginate($q, $r, ['remarks']);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'amount' => 'required|numeric|min:1', 'remarks' => 'nullable|string|max:255']);
        $acc = Account::findOrFail($d['account_id']);
        if ($acc->product_type !== 'savings') {
            throw new BusinessException('Withdrawal requests are for FOSA savings accounts.');
        }
        $days = (int) setting('teller.withdrawal_notice_days', 1);
        $n = WithdrawalNotice::create($d + ['member_id' => $acc->member_id, 'notice_date' => business_date(), 'available_on' => business_date()->copy()->addDays($days), 'created_by' => staff_id()]);

        return $this->ok('Withdrawal request recorded. Cash is available from '.$n->available_on->format('d M Y').' once authorised.');
    }

    public function decide(Request $r, WithdrawalNotice $notice)
    {
        $d = $r->validate(['decision' => 'required|in:authorized,rejected,paid', 'remarks' => 'nullable|string|max:255']);
        if ($d['decision'] === 'paid') {
            if ($notice->status !== 'authorized') {
                throw new BusinessException('Only an authorised request can be marked as paid.');
            }
        } else {
            if ($notice->status !== 'pending') {
                throw new BusinessException('Only a pending request can be authorised or rejected.');
            }
            if ($notice->created_by === staff_id()) {
                throw new BusinessException('Another officer must authorise this request (maker-checker).');
            }
            $this->authorizePerm('teller.withdrawal_notices.approve');
        }
        $notice->update(['status' => $d['decision']] + ($d['decision'] === 'paid' ? [] : ['authorized_by' => staff_id(), 'authorized_at' => now(), 'authorization_remarks' => $d['remarks'] ?? null]));

        return $this->ok('Request '.str_replace('_', ' ', $d['decision']));
    }
}
