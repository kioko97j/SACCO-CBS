<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanWriteoff;
use App\Models\ProvisionRun;
use App\Models\RecoveryAction;
use App\Services\CollectionsService;
use App\Services\SmsService;
use Illuminate\Http\Request;

/** Module 9 Operations: recovery worklist, provisioning runs, write-offs, guarantor recovery. */
class CollectionsController extends Controller
{
    public function __construct(protected CollectionsService $svc) {}

    public function worklist(Request $r)
    {
        $q = Loan::with('member:id,member_no,first_name,last_name,phone', 'product:id,name', 'officer:id,name')->where('status', 'disbursed')->where('days_in_arrears', '>', 0)
            ->when($r->query('class'), fn ($q, $v) => $q->where('risk_class', $v))
            ->when($r->query('mine'), fn ($q) => $q->where('recovery_officer_id', $this->user()->id))
            ->orderByDesc('days_in_arrears');

        return $this->paginate($q, $r, ['loan_no']);
    }

    public function actions(Loan $loan)
    {
        return response()->json(RecoveryAction::where('loan_id', $loan->id)->orderByDesc('id')->get());
    }

    public function storeAction(Request $r, Loan $loan)
    {
        $d = $r->validate(['action_type' => 'required|in:call,visit,sms,demand_letter,promise_to_pay,guarantor_notice,legal', 'notes' => 'nullable|string',
            'promise_date' => 'nullable|required_if:action_type,promise_to_pay|date', 'promise_amount' => 'nullable|required_if:action_type,promise_to_pay|numeric|min:1', 'sms_text' => 'nullable|string']);
        $a = RecoveryAction::create(collect($d)->except('sms_text')->all() + ['loan_id' => $loan->id, 'officer_id' => $this->user()->id, 'promise_status' => $d['action_type'] === 'promise_to_pay' ? 'open' : null]);
        if ($d['action_type'] === 'sms' && ! empty($d['sms_text'])) {
            app(SmsService::class)->send($loan->member->phone, $d['sms_text'], 'collection', $loan->member_id);
        }
        if ($d['action_type'] === 'guarantor_notice') {
            foreach ($loan->guarantors()->where('status', 'accepted')->with('guarantor')->get() as $g) {
                app(SmsService::class)->notify($g->guarantor, 'guarantor_arrears', ['Borrower' => $loan->member->full_name, 'LoanNo' => $loan->loan_no, 'Amount' => $loan->arrears_amount, 'Days' => $loan->days_in_arrears]);
            }
        }

        return response()->json($a, 201);
    }

    public function assignOfficer(Request $r, Loan $loan)
    {
        $loan->update($r->validate(['recovery_officer_id' => 'required|exists:users,id']));

        return $this->ok('Recovery officer assigned');
    }

    // ------------------------------------------------------------- Provisioning

    public function provisionRuns()
    {
        return response()->json(ProvisionRun::orderByDesc('id')->limit(36)->get());
    }

    public function computeProvisions()
    {
        return response()->json($this->svc->computeProvisions(), 201);
    }

    public function submitProvisions(ProvisionRun $run)
    {
        if ($run->status !== 'draft') {
            throw new BusinessException('Only draft runs can be submitted.');
        }
        $run->update(['status' => 'pending_approval']);
        $this->approvals()->submit('provision_run', 'Loan loss provisioning '.$run->run_date.' movement KES '.number_format($run->movement, 2), ['run_id' => $run->id], abs((float) $run->movement), $run);

        return $this->ok('Provisioning submitted for approval.');
    }

    // ------------------------------------------------------------- Write-offs and recoveries

    public function writeoffs(Request $r)
    {
        return $this->paginate(LoanWriteoff::with('loan:id,loan_no,member_id', 'loan.member:id,member_no,first_name,last_name')->orderByDesc('id'), $r, ['board_resolution']);
    }

    public function proposeWriteoff(Request $r, Loan $loan)
    {
        $d = $r->validate(['board_resolution' => 'required|string']);

        return response()->json($this->svc->proposeWriteoff($loan, $d['board_resolution']), 201);
    }

    public function guarantorPlan(Loan $loan)
    {
        return response()->json($this->svc->guarantorRecoveryPlan($loan));
    }

    public function submitGuarantorRecovery(Loan $loan)
    {
        $plan = $this->svc->guarantorRecoveryPlan($loan);
        $this->approvals()->submit('guarantor_recovery', "Recover {$loan->loan_no} from ".count($plan['plan']).' guarantors (KES '.number_format(array_sum(array_column($plan['plan'], 'share')), 2).')',
            ['loan_id' => $loan->id, 'member_id' => $loan->member_id, 'plan' => $plan['plan']], array_sum(array_column($plan['plan'], 'share')), $loan);

        return $this->ok('Guarantor recovery submitted for approval.');
    }

    public function submitOffset(Request $r, Loan $loan)
    {
        $d = $r->validate(['amount' => 'required|numeric|min:1']);
        $free = app(\App\Services\AccountService::class)->freeDeposits($loan->member);
        if ($d['amount'] > $free) {
            throw new BusinessException('Amount exceeds the borrower\'s free deposits (KES '.number_format($free, 2).').');
        }
        $this->approvals()->submit('deposit_offset', "Offset {$loan->loan_no} from own deposits KES ".number_format($d['amount'], 2), ['loan_id' => $loan->id, 'member_id' => $loan->member_id, 'amount' => $d['amount']], (float) $d['amount'], $loan);

        return $this->ok('Deposit offset submitted for approval.');
    }
}
