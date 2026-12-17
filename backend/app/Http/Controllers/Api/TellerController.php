<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CashTransfer;
use App\Models\Member;
use App\Models\TellerTransaction;
use App\Models\Till;
use App\Models\TillSession;
use App\Models\Vault;
use App\Services\AccountService;
use App\Services\TellerService;
use Illuminate\Http\Request;

/** Module 13 Operations: till open/close with denominations, cash deposits/withdrawals, vault transfers. */
class TellerController extends Controller
{
    public function __construct(protected TellerService $svc) {}

    public function myTill()
    {
        $till = Till::with('branch:id,name')->where('user_id', $this->user()->id)->first();
        if (! $till) {
            return response()->json(['till' => null, 'message' => 'You are not assigned a till. The System Administrator assigns tills under Teller Setup.']);
        }
        $today = TellerTransaction::where('till_id', $till->id)->where('business_date', business_date()->toDateString());

        return response()->json([
            'till' => $till, 'session' => TillSession::where('till_id', $till->id)->latest()->first(),
            'denominations' => array_map('floatval', (array) setting('teller.denominations', [1000, 500, 200, 100, 50, 40, 20, 10, 5, 1])),
            'summary' => ['deposits' => (float) (clone $today)->whereIn('type', ['deposit', 'loan_repayment'])->where('status', 'posted')->sum('amount'),
                'withdrawals' => (float) (clone $today)->where('type', 'withdrawal')->where('status', 'posted')->sum('amount'), 'count' => (clone $today)->count()],
            'transactions' => (clone $today)->with('member:id,member_no,first_name,last_name')->orderByDesc('id')->limit(100)->get(),
            'incoming_transfers' => CashTransfer::where('status', 'pending')->where('to_type', 'till')->where('to_id', $till->id)->get(),
            'limits' => $this->user()->limitFor('cash_withdrawal'),
        ]);
    }

    public function open(Request $r)
    {
        $d = $r->validate(['denominations' => 'array']);
        $s = $this->svc->openTill($this->svc->myTill($this->user()), $this->user(), $d['denominations'] ?? []);

        return $this->ok('Till opened', ['session' => $s]);
    }

    public function deposit(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'target' => 'required|in:share,deposit,savings,account,loan,registration,default', 'target_id' => 'nullable|integer',
            'amount' => 'required|numeric|min:1', 'denominations' => 'nullable|array', 'depositor_name' => 'nullable|string', 'depositor_id_no' => 'nullable|string', 'source_of_funds' => 'nullable|string']);
        $tx = $this->svc->deposit($this->svc->myTill($this->user()), $this->user(), Member::findOrFail($d['member_id']), $d);

        return $this->ok("Deposit received. Receipt {$tx->receipt_no}", ['transaction' => $tx->load('member:id,member_no,first_name,last_name')]);
    }

    public function withdraw(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'amount' => 'required|numeric|min:1', 'denominations' => 'nullable|array', 'id_verified' => 'accepted']);
        $tx = $this->svc->withdraw($this->svc->myTill($this->user()), $this->user(), Account::findOrFail($d['account_id']), $d);

        return $this->ok($tx->status === 'pending_approval' ? "Amount above your limit: sent to supervisor for approval (receipt {$tx->receipt_no}). Pay out once approved." : "Withdrawal posted. Receipt {$tx->receipt_no}",
            ['transaction' => $tx->load('member:id,member_no,first_name,last_name')]);
    }

    public function quoteWithdrawal(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'amount' => 'required|numeric|min:1']);
        $acc = Account::findOrFail($d['account_id']);

        return response()->json(['charge' => app(AccountService::class)->withdrawalCharge($acc, (float) $d['amount'], 'counter'), 'available' => $acc->available_balance]);
    }

    public function close(Request $r)
    {
        $d = $r->validate(['denominations' => 'required|array', 'return_to_vault' => 'boolean']);
        $s = $this->svc->closeTill($this->svc->myTill($this->user()), $this->user(), $d['denominations'], $r->boolean('return_to_vault', true));

        return $this->ok($s->difference != 0 ? 'Till closed with a difference of KES '.number_format($s->difference, 2).' - sent to the supervisor for sign-off.' : 'Till closed and balanced.', ['session' => $s]);
    }

    public function receipt(TellerTransaction $tx)
    {
        return response()->json($tx->load('member:id,member_no,first_name,last_name', 'till:id,code', 'user:id,name')->toArray() + ['institution' => setting('institution.name')]);
    }

    // ------------------------------------------------------------- Supervisor views and cash transfers

    public function overview()
    {
        return response()->json([
            'tills' => Till::with('user:id,name', 'branch:id,name')->orderBy('code')->get(),
            'vaults' => Vault::with('branch:id,name')->get(),
            'transfers' => CashTransfer::orderByDesc('id')->limit(50)->get()->map(fn ($t) => $t->setAttribute('from_label', $this->svc->endpointLabel($t->from_type, $t->from_id))->setAttribute('to_label', $this->svc->endpointLabel($t->to_type, $t->to_id))),
            'banks' => \App\Models\BankAccount::where('is_active', true)->get(['id', 'bank_name', 'account_no', 'gl_account_id']),
            'sessions' => TillSession::with('till:id,code', 'user:id,name')->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function journal(Request $r)
    {
        $q = TellerTransaction::with('member:id,member_no,first_name,last_name', 'till:id,code', 'user:id,name')->orderByDesc('id')
            ->when($r->query('date'), fn ($q, $v) => $q->where('business_date', $v))
            ->when($r->query('till_id'), fn ($q, $v) => $q->where('till_id', $v));

        return $this->paginate($q, $r, ['receipt_no', 'depositor_name']);
    }

    public function requestTransfer(Request $r)
    {
        $d = $r->validate(['from_type' => 'required|in:vault,till,bank', 'from_id' => 'required|integer', 'to_type' => 'required|in:vault,till,bank', 'to_id' => 'required|integer',
            'amount' => 'required|numeric|min:1', 'denominations' => 'nullable|array', 'reference' => 'nullable|string|max:100']);
        if ($d['from_type'] === $d['to_type'] && $d['from_id'] == $d['to_id']) {
            throw new BusinessException('Source and destination must differ.');
        }
        $pair = $d['from_type'].'>'.$d['to_type'];
        if (! in_array($pair, ['bank>vault', 'vault>bank', 'vault>till', 'till>vault', 'vault>vault', 'till>till'], true)) {
            throw new BusinessException('Cash moves bank <-> treasury (vault), treasury <-> teller, or treasury <-> treasury.');
        }

        return response()->json($this->svc->requestTransfer($d['from_type'], $d['from_id'], $d['to_type'], $d['to_id'], (float) $d['amount'], $d['denominations'] ?? null, $this->user(), $d['reference'] ?? null), 201);
    }

    /** Fiscal catalogue: every treasury cash movement in a date range (printable slips). */
    public function transfers(Request $r)
    {
        $q = CashTransfer::orderByDesc('id')
            ->when($r->query('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));
        $page = $this->paginate($q, $r, ['reference']);
        $page->getCollection()->transform(fn ($t) => $this->svc->describeTransfer($t));

        return $page;
    }

    public function transferSlip(CashTransfer $transfer)
    {
        return response()->json($this->svc->describeTransfer($transfer) + ['institution' => setting('institution.name'), 'branch' => $this->user()->branch?->name]);
    }

    public function rejectTransfer(CashTransfer $transfer)
    {
        $this->svc->rejectTransfer($transfer, $this->user());

        return $this->ok('Cash transfer rejected');
    }

    public function confirmTransfer(CashTransfer $transfer)
    {
        $this->svc->confirmTransfer($transfer, $this->user());

        return $this->ok('Cash transfer confirmed');
    }
}
