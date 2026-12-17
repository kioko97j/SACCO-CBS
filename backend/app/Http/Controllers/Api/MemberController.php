<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Member;
use App\Models\MemberDocument;
use App\Models\MemberExit;
use App\Services\MemberService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Module 3 Operations: registration, member 360 view, profile changes, documents, exits. */
class MemberController extends Controller
{
    public function __construct(protected MemberService $svc) {}

    public function index(Request $r)
    {
        $q = Member::with('branch:id,name', 'employer:id,name')->orderByDesc('id')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('branch_id'), fn ($q, $v) => $q->where('branch_id', $v));

        return $this->paginate($q, $r, ['member_no', 'first_name', 'last_name', 'middle_name', 'id_number', 'phone', 'payroll_no']);
    }

    /** Quick lookup for pickers: member no, ID, phone or name. */
    public function lookup(Request $r)
    {
        $s = trim((string) $r->query('q'));
        $id = (int) $r->query('id');
        if (strlen($s) < 2 && ! $id) {
            return response()->json([]);
        }
        $rows = Member::when($id, fn ($q) => $q->whereKey($id), fn ($q) => $q->where(fn ($q) => $q->where('member_no', 'like', "{$s}%")->orWhere('id_number', $s)->orWhere('phone', 'like', '%'.ltrim($s, '0+').'%')
            ->orWhereRaw("CONCAT(first_name,' ',last_name) like ?", ["%{$s}%"])))
            ->limit(15)->get()->map(fn ($m) => ['id' => $m->id, 'member_no' => $m->member_no, 'name' => $m->full_name, 'id_number' => $m->id_number, 'phone' => $m->phone, 'status' => $m->status,
                'label' => ($m->member_no ?? 'APPLICANT').' - '.$m->full_name.' ('.$m->id_number.')']);

        return response()->json($rows);
    }

    public function show(Member $member)
    {
        $member->load('branch:id,name', 'employer:id,name', 'category:id,name', 'nominees', 'documents', 'channelUser:id,member_id,status,last_login_at,last_channel');
        $accounts = $member->accounts()->orderBy('product_type')->get()->append(['available_balance', 'product_name']);
        $loans = $member->loans()->with('product:id,name')->orderByDesc('id')->get();
        $guarantees = $member->guarantees()->with('loan:id,loan_no,member_id,status,principal_balance', 'loan.member:id,first_name,last_name,member_no')->orderByDesc('id')->get();
        $guarantors = \App\Models\LoanGuarantor::whereIn('loan_id', $loans->pluck('id'))->with('guarantor:id,member_no,first_name,last_name')->get();
        $pending = ApprovalRequest::where('status', 'pending')->where(fn ($q) => $q->where(fn ($q) => $q->where('subject_type', 'Member')->where('subject_id', $member->id))->orWhere('payload->member_id', $member->id))->get(['id', 'type', 'title', 'created_at']);

        return response()->json([
            'member' => $member, 'accounts' => $accounts, 'loans' => $loans, 'guarantees_given' => $guarantees, 'guarantors' => $guarantors,
            'fixed_deposits' => $member->fixedDeposits()->with('product:id,name')->get(), 'pending_approvals' => $pending,
            'exit' => MemberExit::where('member_id', $member->id)->latest()->first(),
            'summary' => [
                'shares' => (float) $accounts->where('product_type', 'share')->sum('balance'),
                'deposits' => (float) $accounts->where('product_type', 'deposit')->sum('balance'),
                'savings' => (float) $accounts->where('product_type', 'savings')->sum('balance'),
                'loans' => money($loans->where('status', 'disbursed')->sum(fn ($l) => $l->totalOutstanding())),
                'guaranteed' => money($guarantees->where('status', 'accepted')->sum(fn ($g) => $g->amount - $g->released_amount - $g->recovered_amount)),
            ],
        ]);
    }

    protected function rules(?int $id = null): array
    {
        return [
            'first_name' => 'required|string|max:60', 'last_name' => 'required|string|max:60', 'middle_name' => 'nullable|string|max:60', 'group_name' => 'nullable|string|max:120',
            'id_type' => 'nullable|string', 'id_number' => ['required', 'string', 'max:20', Rule::unique('members', 'id_number')->ignore($id)],
            'kra_pin' => 'nullable|string|max:20', 'date_of_birth' => 'nullable|date|before:-18 years', 'gender' => 'nullable|in:male,female',
            'marital_status' => 'nullable|string', 'phone' => 'required|string|min:9|max:15', 'alt_phone' => 'nullable|string', 'email' => 'nullable|email',
            'postal_address' => 'nullable|string', 'physical_address' => 'nullable|string', 'county' => 'nullable|string', 'occupation' => 'nullable|string',
            'member_type' => 'nullable|in:individual,group,corporate,junior', 'category_id' => 'nullable|exists:member_categories,id', 'employer_id' => 'nullable|exists:employers,id', 'payroll_no' => 'nullable|string', 'guardian_name' => 'nullable|string',
            'gross_salary' => 'nullable|numeric|min:0', 'net_salary' => 'nullable|numeric|min:0', 'monthly_contribution' => 'nullable|numeric|min:0',
            'branch_id' => 'nullable|exists:branches,id', 'is_pep' => 'boolean', 'is_staff' => 'boolean', 'is_board_member' => 'boolean', 'source_of_funds' => 'nullable|string',
            'recruited_by' => 'nullable|string', 'marketing_consent' => 'boolean', 'data_consent' => 'sometimes|accepted',
            'nominees' => 'array', 'nominees.*.type' => 'nullable|in:nominee,next_of_kin', 'nominees.*.name' => 'required|string', 'nominees.*.relationship' => 'required|string',
            'nominees.*.id_number' => 'nullable|string', 'nominees.*.phone' => 'nullable|string', 'nominees.*.date_of_birth' => 'nullable|date', 'nominees.*.percentage' => 'nullable|numeric|min:0|max:100', 'nominees.*.guardian_name' => 'nullable|string',
        ];
    }

    public function store(Request $r)
    {
        $d = $r->validate($this->rules());
        unset($d['data_consent']);
        $m = $this->svc->register($d);

        return response()->json(['message' => "Application received for {$m->full_name}. Pending approval and registration fee.", 'member' => $m], 201);
    }

    public function duplicates(Request $r)
    {
        return response()->json($this->svc->duplicates($r->only('id_number', 'phone', 'kra_pin', 'first_name', 'last_name', 'date_of_birth')));
    }

    /** Sensitive profile changes (phone, bank, nominees, employer) go through maker-checker. */
    public function update(Request $r, Member $member)
    {
        $rules = collect($this->rules($member->id))->map(fn ($v) => is_array($v) ? array_map(fn ($x) => $x === 'required' ? 'sometimes' : $x, $v) : str_replace('required', 'sometimes', $v))->except('data_consent')->all();
        $d = $r->validate($rules);
        $changes = [];
        foreach ($d as $k => $v) {
            if ($k === 'nominees' || (string) $member->{$k} !== (string) $v) {
                $changes[$k] = $v;
            }
        }
        if (! $changes) {
            throw new BusinessException('No changes detected.');
        }
        if (isset($changes['nominees'])) {
            $pct = array_sum(array_column(array_filter($changes['nominees'], fn ($n) => ($n['type'] ?? 'nominee') === 'nominee'), 'percentage'));
            if ($pct > 0 && abs($pct - 100) > 0.01) {
                throw new BusinessException('Nominee percentages must total 100%.');
            }
        }
        $req = $this->approvals()->submit('profile_change', "Profile change {$member->member_no} {$member->full_name}: ".implode(', ', array_keys($changes)), ['member_id' => $member->id, 'changes' => $changes], 0, $member, $member->isInsider());

        return response()->json(['message' => 'Changes submitted for approval.', 'approval_id' => $req->id], 202);
    }

    public function setStatus(Request $r, Member $member)
    {
        $d = $r->validate(['status' => 'required|in:active,suspended,dormant,deceased', 'reason' => 'required|string']);
        if (in_array($member->status, ['applicant', 'withdrawn', 'rejected'])) {
            throw new BusinessException('Status cannot be changed for this member.');
        }
        $old = $member->status;
        $member->update(['status' => $d['status']]);
        $member->writeAudit('status_change', ['status' => $old], ['status' => $d['status']], $d['reason']);

        return $this->ok('Status updated');
    }

    public function uploadDocument(Request $r, Member $member)
    {
        $d = $r->validate(['document_type' => 'required|string', 'file' => 'required|file|max:5120|mimes:jpg,jpeg,png,pdf']);
        $path = $r->file('file')->store("members/{$member->id}", 'local');
        $doc = MemberDocument::create(['member_id' => $member->id, 'document_type' => $d['document_type'], 'file_path' => $path, 'original_name' => $r->file('file')->getClientOriginalName(), 'uploaded_by' => $this->user()->id]);
        if (in_array($d['document_type'], ['photo', 'signature'])) {
            $member->update([$d['document_type'] === 'photo' ? 'photo_path' : 'signature_path' => $path]);
        }

        return response()->json($doc, 201);
    }

    public function document(MemberDocument $document)
    {
        return response()->file(storage_path('app/private/'.$document->file_path));
    }

    // ------------------------------------------------------------- Exits

    public function exits(Request $r)
    {
        return $this->paginate(MemberExit::with('member:id,member_no,first_name,last_name')->orderByDesc('id'), $r, ['reason', 'status']);
    }

    public function giveNotice(Request $r, Member $member)
    {
        $d = $r->validate(['reason' => 'required|string', 'exit_type' => 'required|in:withdrawal,deceased,expulsion']);
        $exit = $this->svc->giveNotice($member, $d['reason'], $d['exit_type']);

        return response()->json(['message' => 'Exit notice recorded. Earliest exit date '.$exit->earliest_exit_date->toDateString(), 'exit' => $exit], 201);
    }

    public function exitComputation(Member $member)
    {
        return response()->json($this->svc->computeExit($member));
    }

    public function submitExit(MemberExit $exit)
    {
        if ($exit->status !== 'notice') {
            throw new BusinessException('Exit is not at notice stage.');
        }
        $c = $this->svc->computeExit($exit->member);
        if ($c['blocking']) {
            throw new BusinessException(implode(' ', $c['blocking']));
        }
        $exit->update(['status' => 'pending_approval', 'computation' => $c, 'net_refund' => $c['net_refund']]);
        $this->approvals()->submit('member_exit', "Exit settlement {$exit->member->member_no} {$exit->member->full_name} net KES ".number_format($c['net_refund'], 2),
            ['exit_id' => $exit->id, 'member_id' => $exit->member_id], max(0, $c['net_refund']), $exit, $exit->member->isInsider());

        return $this->ok('Exit settlement submitted for approval.');
    }
}
