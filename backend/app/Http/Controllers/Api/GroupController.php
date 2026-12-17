<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\GroupApportionment;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\MemberGroupMember;
use App\Services\AccountService;
use App\Services\LoanService;
use App\Services\NumberingService;
use App\Services\PostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Module 22 Operations: micro-credit groups, their members, and apportionment of one group payment across members. */
class GroupController extends Controller
{
    public function index(Request $r)
    {
        $q = MemberGroup::with('officer:id,name', 'branch:id,name')->withCount(['members' => fn ($q) => $q->where('is_active', true)])->orderBy('name')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['group_no', 'name', 'meeting_place']);
    }

    public function show(MemberGroup $group)
    {
        $group->load('officer', 'branch:id,name');
        $members = MemberGroupMember::with('member:id,member_no,first_name,last_name,phone,status')->where('member_group_id', $group->id)->orderByDesc('is_active')->orderBy('role')->get();
        $ids = $members->where('is_active', true)->pluck('member_id');
        $loans = \App\Models\Loan::whereIn('member_id', $ids)->where('status', 'disbursed')->get(['id', 'member_id', 'loan_no', 'principal_balance', 'arrears_amount']);
        $savings = \App\Models\Account::whereIn('member_id', $ids)->whereIn('product_type', ['deposit', 'savings'])->get(['member_id', 'product_type', 'balance']);

        return response()->json(['group' => $group, 'members' => $members->map(fn ($gm) => $gm->toArray() + [
            'deposits' => money($savings->where('member_id', $gm->member_id)->where('product_type', 'deposit')->sum('balance')),
            'savings' => money($savings->where('member_id', $gm->member_id)->where('product_type', 'savings')->sum('balance')),
            'loan_balance' => money($loans->where('member_id', $gm->member_id)->sum('principal_balance')),
            'arrears' => money($loans->where('member_id', $gm->member_id)->sum('arrears_amount')),
        ]), 'apportionments' => GroupApportionment::where('member_group_id', $group->id)->latest('id')->limit(20)->get()]);
    }

    protected function validated(Request $r): array
    {
        return $r->validate(['name' => 'required|string|max:120', 'credit_officer_id' => 'nullable|exists:credit_officers,id', 'branch_id' => 'nullable|exists:branches,id',
            'registration_date' => 'nullable|date', 'meeting_day' => 'nullable|in:monday,tuesday,wednesday,thursday,friday,saturday,sunday',
            'meeting_frequency' => 'required|in:weekly,fortnightly,monthly', 'meeting_place' => 'nullable|string|max:120', 'status' => 'nullable|in:active,dormant,closed', 'remarks' => 'nullable|string|max:255']);
    }

    public function store(Request $r)
    {
        $g = MemberGroup::create($this->validated($r) + ['group_no' => app(NumberingService::class)->next('member_group')]);

        return response()->json(['message' => "Group {$g->group_no} created", 'group' => $g], 201);
    }

    public function update(Request $r, MemberGroup $group)
    {
        $group->update($this->validated($r));

        return $this->ok('Group updated');
    }

    public function addMember(Request $r, MemberGroup $group)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'role' => 'required|in:chairperson,secretary,treasurer,member']);
        $m = Member::findOrFail($d['member_id']);
        if ($m->status !== 'active') {
            throw new BusinessException("{$m->full_name} is not an active member.");
        }
        if ($d['role'] !== 'member' && MemberGroupMember::where('member_group_id', $group->id)->where('role', $d['role'])->where('is_active', true)->where('member_id', '!=', $m->id)->exists()) {
            throw new BusinessException("The group already has a {$d['role']}.");
        }
        MemberGroupMember::updateOrCreate(['member_group_id' => $group->id, 'member_id' => $m->id], ['role' => $d['role'], 'is_active' => true, 'joined_on' => business_date()]);

        return $this->ok("{$m->full_name} added as {$d['role']}");
    }

    public function removeMember(MemberGroup $group, Member $member)
    {
        MemberGroupMember::where('member_group_id', $group->id)->where('member_id', $member->id)->update(['is_active' => false]);

        return $this->ok("{$member->full_name} removed from the group");
    }

    /** One payment received for the group (bank, cash, M-Pesa) split across members' accounts and loans in one journal. */
    public function apportion(Request $r, MemberGroup $group)
    {
        $d = $r->validate(['amount' => 'required|numeric|min:1', 'debit_gl_id' => 'required|exists:gl_accounts,id', 'reference' => 'nullable|string|max:100',
            'lines' => 'required|array|min:1', 'lines.*.member_id' => 'required|exists:members,id', 'lines.*.target' => 'required|in:default,deposit,share,savings,loan',
            'lines.*.target_id' => 'nullable|integer', 'lines.*.amount' => 'required|numeric|min:0']);
        $lines = array_values(array_filter($d['lines'], fn ($l) => (float) $l['amount'] > 0));
        $sum = money(array_sum(array_column($lines, 'amount')));
        if (abs($sum - money($d['amount'])) > 0.004) {
            throw new BusinessException('The member amounts ('.number_format($sum, 2).') must add up to the amount received ('.number_format($d['amount'], 2).').');
        }
        $memberIds = MemberGroupMember::where('member_group_id', $group->id)->where('is_active', true)->pluck('member_id')->all();
        foreach ($lines as $l) {
            if (! in_array((int) $l['member_id'], $memberIds, true)) {
                throw new BusinessException('Every member in the apportionment must be an active member of the group.');
            }
        }
        $no = app(NumberingService::class)->next('apportionment');
        $ap = DB::transaction(function () use ($group, $d, $lines, $no) {
            $credits = [];
            $loanApps = [];
            foreach ($lines as $l) {
                [$c, $apps] = app(AccountService::class)->allocationLines(Member::findOrFail($l['member_id']), $l['target'], $l['target_id'] ?? null, (float) $l['amount']);
                $credits = array_merge($credits, $c);
                $loanApps = array_merge($loanApps, $apps);
            }
            $j = app(PostingService::class)->post(['narration' => "Group apportionment {$no} {$group->name}", 'source' => 'microcredit', 'type' => 'GRP-APPORTION',
                'reference' => $d['reference'] ?? $no, 'branch_id' => $group->branch_id, 'lines' => array_merge([['gl' => $d['debit_gl_id'], 'debit' => money($d['amount'])]], $credits)]);
            foreach ($loanApps as [$loan, $components]) {
                app(LoanService::class)->applyRepayment($loan, $components, $j, 'group', $d['reference'] ?? $no);
            }

            return GroupApportionment::create(['apportionment_no' => $no, 'member_group_id' => $group->id, 'amount' => $d['amount'], 'debit_gl_id' => $d['debit_gl_id'],
                'reference' => $d['reference'] ?? null, 'business_date' => business_date(), 'lines' => $lines, 'journal_id' => $j->id, 'posted_by' => staff_id()]);
        });

        return $this->ok("Apportionment {$ap->apportionment_no} posted", ['apportionment' => $ap]);
    }

    public function apportionments(Request $r)
    {
        $q = GroupApportionment::with('group:id,group_no,name')->latest('id')->when($r->query('member_group_id'), fn ($q, $v) => $q->where('member_group_id', $v));

        return $this->paginate($q, $r, ['apportionment_no', 'reference']);
    }
}
