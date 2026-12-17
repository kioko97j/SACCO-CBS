<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\ChequeBook;
use App\Models\ExternalCheque;
use App\Models\InhouseCheque;
use App\Models\UnpayReason;
use App\Services\ChequeService;
use Illuminate\Http\Request;

/** Module 24 Operations: external cheques (deposit, banking, clearance, unpay), in-house cheques (write, print, paid, cancel), cheque books. */
class ChequeController extends Controller
{
    public function __construct(protected ChequeService $svc) {}

    // ------------------------------------------------------------ External
    public function external(Request $r)
    {
        $q = ExternalCheque::with('member:id,member_no,first_name,last_name', 'account:id,account_no', 'type:id,name')->latest('id')
            ->when($r->query('status'), fn ($q, $v) => $q->whereIn('status', explode(',', $v)))
            ->when($r->query('from'), fn ($q, $v) => $q->where('received_date', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->where('received_date', '<=', $v));
        $page = $this->paginate($q, $r, ['cheque_no', 'drawer', 'drawer_bank'], 50);
        $page->getCollection()->transform(fn ($c) => $c->setAttribute('matured', $c->maturity_date && $c->maturity_date->lte(business_date())));

        return $page;
    }

    public function deposit(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'cheque_type_id' => 'required|exists:cheque_types,id', 'cheque_no' => 'required|string|max:30',
            'drawer' => 'required|string|max:120', 'drawer_bank' => 'required|string|max:120', 'drawer_branch' => 'nullable|string|max:120', 'amount' => 'required|numeric|min:1',
            'reference' => 'nullable|string|max:100']);
        $c = $this->svc->deposit($d);

        return $this->ok("Cheque {$c->cheque_no} received. Funds are held until it clears on ".$c->maturity_date->format('d M Y').'.', ['cheque' => $c]);
    }

    public function bank(Request $r)
    {
        $d = $r->validate(['ids' => 'required|array|min:1', 'bank_account_id' => 'required|exists:bank_accounts,id']);
        $n = $this->svc->bank($d['ids'], BankAccount::findOrFail($d['bank_account_id']));

        return $this->ok("{$n} cheque(s) banked");
    }

    public function clearance(Request $r)
    {
        $d = $r->validate(['ids' => 'required|array|min:1', 'action' => 'required|in:pay,unpay', 'unpay_reason_id' => 'nullable|required_if:action,unpay|exists:unpay_reasons,id']);
        $reason = $d['action'] === 'unpay' ? UnpayReason::findOrFail($d['unpay_reason_id']) : null;
        $n = 0;
        $cheques = ExternalCheque::whereIn('id', $d['ids'])->get();
        if ($cheques->isEmpty()) {
            throw new BusinessException('Select at least one cheque.');
        }
        foreach ($cheques as $c) {
            $reason ? $this->svc->unpay($c, $reason) : $this->svc->clear($c);
            $n++;
        }

        return $this->ok($reason ? "{$n} cheque(s) unpaid and reversed" : "{$n} cheque(s) cleared; funds released");
    }

    // ------------------------------------------------------------ In-house
    public function inhouse(Request $r)
    {
        $q = InhouseCheque::with('member:id,member_no,first_name,last_name', 'account:id,account_no', 'glAccount:id,code,name', 'bankAccount:id,bank_name,account_no')->latest('id')
            ->when($r->query('status'), fn ($q, $v) => $q->whereIn('status', explode(',', $v)));

        return $this->paginate($q, $r, ['voucher_no', 'payee', 'cheque_no', 'reference'], 50);
    }

    public function write(Request $r)
    {
        $d = $r->validate(['source' => 'required|in:gl,account', 'gl_account_id' => 'nullable|required_if:source,gl|exists:gl_accounts,id',
            'account_id' => 'nullable|required_if:source,account|exists:accounts,id', 'cost_centre_id' => 'nullable|exists:cost_centres,id',
            'amount' => 'required|numeric|min:1', 'payee' => 'required|string|max:120', 'reference' => 'nullable|string|max:100', 'apply_charges' => 'boolean']);
        $c = $this->svc->write($d);

        return $this->ok("Cheque {$c->voucher_no} written to ".rtrim($c->payee, '.').". Print it from In-House > Printing.", ['cheque' => $c]);
    }

    public function print(Request $r, InhouseCheque $cheque)
    {
        $d = $r->validate(['cheque_no' => 'required|string|max:30', 'bank_account_id' => 'required|exists:bank_accounts,id']);
        $c = $this->svc->print($cheque, $d['cheque_no'], BankAccount::findOrFail($d['bank_account_id']));

        return $this->ok("Cheque {$c->cheque_no} ready to print", ['cheque' => $c->load('bankAccount')]);
    }

    public function show(InhouseCheque $cheque)
    {
        return response()->json($cheque->load('bankAccount', 'member:id,member_no,first_name,last_name')->toArray() + ['institution' => setting('institution.name')]);
    }

    public function paid(InhouseCheque $cheque)
    {
        $this->svc->markPaid($cheque);

        return $this->ok('Cheque marked as paid by the bank');
    }

    public function cancel(Request $r, InhouseCheque $cheque)
    {
        $this->svc->cancel($cheque, $r->validate(['reason' => 'required|string|max:200'])['reason']);

        return $this->ok('Cheque cancelled and its entry reversed');
    }

    // ------------------------------------------------------------ Cheque books
    public function books(Request $r)
    {
        $q = ChequeBook::with('member:id,member_no,first_name,last_name', 'account:id,account_no')->latest('id');

        return $this->paginate($q, $r, ['remarks']);
    }

    public function issueBook(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'leaves' => 'required|integer|min:10|max:200', 'first_no' => 'required|integer|min:1', 'remarks' => 'nullable|string|max:255']);
        $acc = Account::findOrFail($d['account_id']);
        if ($acc->product_type !== 'savings' || $acc->status !== 'active') {
            throw new BusinessException('Cheque books are issued on active FOSA savings accounts only.');
        }
        $last = $d['first_no'] + $d['leaves'] - 1;
        if (ChequeBook::where('account_id', $acc->id)->where('status', 'issued')->where('first_no', '<=', $last)->where('last_no', '>=', $d['first_no'])->exists()) {
            throw new BusinessException('These leaf numbers overlap a cheque book already issued on this account.');
        }
        $b = ChequeBook::create($d + ['member_id' => $acc->member_id, 'last_no' => $last, 'issued_on' => business_date(), 'created_by' => staff_id()]);

        return $this->ok("Cheque book issued: leaves {$b->first_no} to {$b->last_no}");
    }

    public function cancelBook(ChequeBook $book)
    {
        $book->update(['status' => 'cancelled']);

        return $this->ok('Cheque book cancelled');
    }
}
