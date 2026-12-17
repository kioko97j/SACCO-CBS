<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountHold;
use App\Models\ContributionChange;
use App\Models\Member;
use App\Models\SavingsProduct;
use App\Models\ShareTransfer;
use App\Models\StandingOrder;
use App\Services\AccountService;
use Illuminate\Http\Request;

/** Modules 4-6 Operations: shares, BOSA deposits, FOSA savings accounts, holds, transfers, statements. */
class AccountController extends Controller
{
    public function __construct(protected AccountService $svc) {}

    public function index(Request $r)
    {
        $q = Account::with('member:id,member_no,first_name,last_name')->orderByDesc('id')
            ->when($r->query('product_type'), fn ($q, $v) => $q->where('product_type', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('member_id'), fn ($q, $v) => $q->where('member_id', $v));
        $page = $this->paginate($q, $r, ['account_no', 'name']);
        $page->getCollection()->each->append(['available_balance', 'product_name']);

        return $page;
    }

    public function show(Account $account)
    {
        return response()->json($account->load('member:id,member_no,first_name,last_name,phone', 'holds')->append(['available_balance', 'product_name']));
    }

    public function statement(Request $r, Account $account)
    {
        $from = $r->query('from', business_date()->copy()->subMonths(3)->toDateString());
        $to = $r->query('to', business_date()->toDateString());
        $opening = (float) ($account->transactions()->where('transaction_date', '<', $from)->orderByDesc('id')->value('balance_after') ?? 0);
        $rows = $account->transactions()->whereBetween('transaction_date', [$from, $to])->orderBy('id')->get();

        return response()->json(['account' => $account->append(['available_balance', 'product_name'])->load('member:id,member_no,first_name,last_name'), 'from' => $from, 'to' => $to,
            'opening_balance' => $opening, 'closing_balance' => $rows->last()?->balance_after ?? $opening, 'transactions' => $rows,
            'totals' => ['debit' => money($rows->sum('debit')), 'credit' => money($rows->sum('credit'))]]);
    }

    /** Open an additional FOSA savings account (target saver, holiday, junior...). */
    public function open(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'savings_product_id' => 'required|exists:savings_products,id', 'name' => 'nullable|string',
            'target_amount' => 'nullable|numeric', 'target_date' => 'nullable|date', 'mandate' => 'nullable|string']);
        $m = Member::findOrFail($d['member_id']);
        if ($m->status !== 'active') {
            throw new BusinessException('Accounts can only be opened for active members.');
        }
        $p = SavingsProduct::findOrFail($d['savings_product_id']);
        $acc = $this->svc->open($m, 'savings', $p, array_filter(['name' => $d['name'] ?? null, 'target_amount' => $d['target_amount'] ?? null, 'target_date' => $d['target_date'] ?? null, 'mandate' => $d['mandate'] ?? null]));

        return response()->json(['message' => "Account {$acc->account_no} opened".($acc->status === 'pending' ? ' (pending opening deposit)' : ''), 'account' => $acc], 201);
    }

    public function setStatus(Request $r, Account $account)
    {
        $d = $r->validate(['status' => 'required|in:active,frozen,dormant,closed', 'reason' => 'required|string']);
        if ($d['status'] === 'closed' && abs((float) $account->balance) > 0.004) {
            throw new BusinessException('Only zero-balance accounts can be closed.');
        }
        if ($d['status'] === 'closed' && $account->product_type !== 'savings') {
            throw new BusinessException('Share and deposit accounts close only through member exit.');
        }
        $old = $account->status;
        $account->update(['status' => $d['status'], 'closed_at' => $d['status'] === 'closed' ? business_date() : null]);
        $account->writeAudit('status_change', ['status' => $old], ['status' => $d['status']], $d['reason']);

        return $this->ok('Account status updated');
    }

    // ------------------------------------------------------------- Holds & liens

    public function holds(Request $r)
    {
        return $this->paginate(AccountHold::with('account:id,account_no,member_id', 'account.member:id,member_no,first_name,last_name')->orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v)), $r, ['reason', 'reference']);
    }

    public function placeHold(Request $r)
    {
        $d = $r->validate(['account_id' => 'required|exists:accounts,id', 'amount' => 'required|numeric|min:1', 'reason' => 'required|string', 'reference' => 'nullable|string']);
        $h = $this->svc->placeHold(Account::findOrFail($d['account_id']), (float) $d['amount'], $d['reason'], $d['reference'] ?? null);

        return response()->json(['message' => 'Hold placed', 'hold' => $h], 201);
    }

    public function releaseHold(AccountHold $hold)
    {
        $this->svc->releaseHold($hold);

        return $this->ok('Hold released');
    }

    // ------------------------------------------------------------- Transfers and payments from savings

    /** Savings -> another account, share purchase, deposit top-up or loan repayment. */
    public function transfer(Request $r)
    {
        $d = $r->validate(['from_account_id' => 'required|exists:accounts,id', 'target' => 'required|in:account,share,deposit,savings,loan', 'target_id' => 'nullable|integer',
            'to_member_id' => 'nullable|exists:members,id', 'amount' => 'required|numeric|min:1', 'narration' => 'nullable|string']);
        $from = Account::findOrFail($d['from_account_id']);
        if ($from->product_type !== 'savings') {
            throw new BusinessException('Payments can only be made from a FOSA savings account.');
        }
        $this->svc->assertCanWithdraw($from, (float) $d['amount'], 'transfer');
        $member = Member::findOrFail($d['to_member_id'] ?? $from->member_id);
        $j = $this->svc->receive(['member' => $member, 'target' => $d['target'], 'target_id' => $d['target_id'] ?? null, 'amount' => $d['amount'],
            'debit_gl' => $from->glAccountId(), 'debit_account_id' => $from->id, 'channel' => 'internal', 'type' => 'TRF',
            'narration' => $d['narration'] ?? "Transfer from {$from->account_no}"]);

        return $this->ok("Transfer posted ({$j->journal_no})", ['journal' => $j]);
    }

    // ------------------------------------------------------------- Shares

    public function shareTransfers(Request $r)
    {
        return $this->paginate(ShareTransfer::with('fromMember:id,member_no,first_name,last_name', 'toMember:id,member_no,first_name,last_name')->orderByDesc('id'), $r, ['status']);
    }

    public function storeShareTransfer(Request $r)
    {
        $d = $r->validate(['from_member_id' => 'required|exists:members,id', 'to_member_id' => 'required|different:from_member_id|exists:members,id', 'amount' => 'required|numeric|min:1']);
        $from = Member::findOrFail($d['from_member_id']);
        $acc = $from->account('share');
        if (! $acc || (float) $acc->balance < (float) $d['amount']) {
            throw new BusinessException('Insufficient share capital to transfer.');
        }
        $fee = (float) ($acc->productModel()?->transfer_fee ?? 0);
        $t = ShareTransfer::create($d + ['fee' => $fee, 'status' => 'pending', 'created_by' => $this->user()->id]);
        $this->approvals()->submit('share_transfer', "Share transfer {$from->member_no} -> ".Member::find($d['to_member_id'])->member_no.' KES '.number_format($d['amount'], 2), ['transfer_id' => $t->id, 'member_id' => $from->id], (float) $d['amount'], $t);

        return response()->json(['message' => 'Share transfer submitted for approval.', 'transfer' => $t], 201);
    }

    // ------------------------------------------------------------- Deposits

    public function contributions(Request $r)
    {
        $month = $r->query('month', business_date()->format('Y-m'));

        return response()->json(app(\App\Services\ReportService::class)->run('contribution_defaulters', ['month' => $month]));
    }

    public function contributionChanges(Request $r)
    {
        return $this->paginate(ContributionChange::with('member:id,member_no,first_name,last_name')->orderByDesc('id'), $r, ['status']);
    }

    public function storeContributionChange(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'new_amount' => 'required|numeric|min:0', 'effective_date' => 'required|date']);
        $m = Member::findOrFail($d['member_id']);
        $min = (float) ($m->account('deposit')?->productModel()?->min_monthly_contribution ?? 0);
        if ($d['new_amount'] < $min) {
            throw new BusinessException('Below the minimum monthly contribution of KES '.number_format($min));
        }
        $c = ContributionChange::create($d + ['old_amount' => $m->monthly_contribution, 'status' => 'pending', 'channel' => 'branch']);
        $this->approvals()->submit('contribution_change', "Contribution change {$m->member_no}: ".number_format($m->monthly_contribution).' -> '.number_format($d['new_amount']), ['change_id' => $c->id, 'member_id' => $m->id], 0, $c);

        return response()->json(['message' => 'Submitted for approval.', 'change' => $c], 201);
    }

    public function standingOrders(Request $r)
    {
        return $this->paginate(StandingOrder::with('member:id,member_no,first_name,last_name', 'fromAccount:id,account_no')->orderByDesc('id'), $r, ['status', 'to_type']);
    }

    public function storeStandingOrder(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'from_account_id' => 'required|exists:accounts,id', 'to_type' => 'required|in:share,deposit,savings,loan,account',
            'to_id' => 'nullable|integer', 'amount' => 'required|numeric|min:1', 'day_of_month' => 'required|integer|min:1|max:28', 'start_date' => 'required|date', 'end_date' => 'nullable|date|after:start_date']);
        $acc = Account::findOrFail($d['from_account_id']);
        if ($acc->member_id != $d['member_id'] || $acc->product_type !== 'savings') {
            throw new BusinessException('Standing orders run from the member\'s own savings account.');
        }

        return response()->json(StandingOrder::create($d + ['status' => 'active']), 201);
    }

    public function updateStandingOrder(Request $r, StandingOrder $order)
    {
        $order->update($r->validate(['amount' => 'sometimes|numeric|min:1', 'day_of_month' => 'sometimes|integer|min:1|max:28', 'end_date' => 'nullable|date', 'status' => 'sometimes|in:active,suspended,cancelled']));

        return response()->json($order);
    }
}
