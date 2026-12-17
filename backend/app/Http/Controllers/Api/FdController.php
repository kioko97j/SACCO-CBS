<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\FdProduct;
use App\Models\FixedDeposit;
use App\Models\Member;
use App\Services\FixedDepositService;
use Illuminate\Http\Request;

/** Module 7 Operations: booking, rate quote, premature break, maturity instructions. */
class FdController extends Controller
{
    public function __construct(protected FixedDepositService $svc) {}

    public function index(Request $r)
    {
        $q = FixedDeposit::with('member:id,member_no,first_name,last_name', 'product:id,name')->orderByDesc('id')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['fd_no']);
    }

    public function show(FixedDeposit $fd)
    {
        return response()->json($fd->load('member:id,member_no,first_name,last_name', 'product'));
    }

    public function quote(Request $r)
    {
        $d = $r->validate(['fd_product_id' => 'required|exists:fd_products,id', 'amount' => 'required|numeric|min:1', 'term_months' => 'required|integer|min:1']);
        $p = FdProduct::findOrFail($d['fd_product_id']);
        $rate = $this->svc->rateFor($p, (int) $d['term_months'], (float) $d['amount']);
        $gross = money($d['amount'] * $rate / 100 * $d['term_months'] / 12);
        $wht = money($gross * (float) $p->wht_rate / 100);

        return response()->json(['rate' => $rate, 'gross_interest' => $gross, 'wht' => $wht, 'net_interest' => money($gross - $wht), 'maturity_value' => money($d['amount'] + $gross - $wht),
            'maturity_date' => business_date()->addMonthsNoOverflow((int) $d['term_months'])->toDateString()]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'fd_product_id' => 'required|exists:fd_products,id', 'amount' => 'required|numeric|min:1',
            'term_months' => 'required|integer|min:1', 'rate' => 'nullable|numeric|min:0', 'maturity_instruction' => 'nullable|in:rollover_principal,rollover_all,pay_fosa,pay_mpesa,pay_bank',
            'funding' => 'required|in:fosa,mpesa', 'funding_account_id' => 'required_if:funding,fosa|nullable|exists:accounts,id']);
        $fd = $this->svc->book(Member::findOrFail($d['member_id']), FdProduct::findOrFail($d['fd_product_id']), $d);

        return response()->json(['message' => match (true) {
            $fd->status === 'active' => "Fixed deposit {$fd->fd_no} booked and funded.",
            (bool) $fd->rate_overridden => "Fixed deposit {$fd->fd_no} pending approval of the rate override.",
            default => "Fixed deposit {$fd->fd_no} created; awaiting M-Pesa funding (Paybill account {$fd->fd_no}).",
        }, 'fd' => $fd], 201);
    }

    public function updateInstruction(Request $r, FixedDeposit $fd)
    {
        $d = $r->validate(['maturity_instruction' => 'required|in:rollover_principal,rollover_all,pay_fosa,pay_mpesa,pay_bank']);
        $fd->update($d);

        return $this->ok('Maturity instruction updated');
    }

    public function requestBreak(Request $r, FixedDeposit $fd)
    {
        $reason = $r->validate(['reason' => 'required|string'])['reason'];
        if ($fd->status !== 'active') {
            throw new BusinessException('Only active deposits can be broken.');
        }
        if ((float) $fd->lien_amount > 0) {
            throw new BusinessException('Deposit is under lien as loan security.');
        }
        $this->approvals()->submit('fd_break', "Premature break {$fd->fd_no}: {$reason}", ['fd_id' => $fd->id, 'member_id' => $fd->member_id], (float) $fd->principal, $fd);

        return $this->ok('Premature withdrawal submitted for approval.');
    }
}
