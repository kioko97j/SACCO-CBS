<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanCollateral;
use App\Models\LoanGuarantor;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\AccountService;
use App\Services\LoanService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Module 8 Operations: application, guarantors, appraisal, approval, disbursement, repayment, rescheduling. */
class LoanController extends Controller
{
    public function __construct(protected LoanService $svc) {}

    public function index(Request $r)
    {
        $q = Loan::with('member:id,member_no,first_name,last_name', 'product:id,name,code')->orderByDesc('id')
            ->when($r->query('status'), fn ($q, $v) => $q->whereIn('status', explode(',', $v)))
            ->when($r->query('product_id'), fn ($q, $v) => $q->where('loan_product_id', $v))
            ->when($r->query('member_id'), fn ($q, $v) => $q->where('member_id', $v))
            ->when($r->query('in_arrears'), fn ($q) => $q->where('days_in_arrears', '>', 0));

        return $this->paginate($q, $r, ['loan_no']);
    }

    public function show(Loan $loan)
    {
        $loan->load('member:id,member_no,first_name,last_name,phone,employer_id,net_salary', 'product', 'schedules', 'guarantors.guarantor:id,member_no,first_name,last_name,phone',
            'collaterals', 'recoveryActions', 'officer:id,name');

        return response()->json($loan->toArray() + [
            'transactions' => $loan->transactions()->orderByDesc('id')->limit(200)->get(),
            'total_outstanding' => $loan->totalOutstanding(),
            'breakdown' => in_array($loan->status, ['approved', 'offer_accepted']) ? rescue(fn () => $this->svc->disbursementBreakdown($loan), null, false) : null,
            'settlement' => $loan->status === 'disbursed' ? $this->svc->settlement($loan) : null,
        ]);
    }

    public function products()
    {
        return response()->json(LoanProduct::where('is_active', true)->orderBy('name')->get());
    }

    public function eligibility(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'loan_product_id' => 'required|exists:loan_products,id', 'topup_of_loan_id' => 'nullable|integer']);

        return response()->json($this->svc->eligibility(Member::findOrFail($d['member_id']), LoanProduct::findOrFail($d['loan_product_id']), $d['topup_of_loan_id'] ?? null)
            + ['credit_score' => $this->svc->creditScore(Member::find($d['member_id']))]);
    }

    /** Repayment schedule calculator (also used by the member portal). */
    public function calculator(Request $r)
    {
        $d = $r->validate(['loan_product_id' => 'required|exists:loan_products,id', 'amount' => 'required|numeric|min:1', 'period_months' => 'required|integer|min:1']);
        $p = LoanProduct::findOrFail($d['loan_product_id']);
        $rows = $this->svc->schedule((float) $d['amount'], (float) $p->interest_rate, (int) $d['period_months'], $p->interest_method, business_date(), (int) $p->grace_period, $p->rate_basis, $p->due_day);
        $tmp = new Loan(['amount_approved' => $d['amount'], 'loan_product_id' => $p->id]);
        $tmp->setRelation('product', $p);
        $b = rescue(fn () => $this->svc->disbursementBreakdown($tmp), null, false);

        return response()->json(['schedule' => $rows, 'summary' => $this->svc->scheduleSummary($rows, $b['charges_total'] ?? 0), 'breakdown' => $b]);
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'member_id' => 'required|exists:members,id', 'loan_product_id' => 'required|exists:loan_products,id', 'amount' => 'required|numeric|min:1',
            'period_months' => 'required|integer|min:1', 'purpose' => 'nullable|string', 'repayment_method' => 'nullable|in:checkoff,mpesa,standing_order,salary',
            'disbursement_channel' => 'nullable|in:fosa,mpesa,bank,third_party', 'topup_of_loan_id' => 'nullable|integer',
            'guarantors' => 'array', 'guarantors.*.member_id' => 'required|exists:members,id', 'guarantors.*.amount' => 'required|numeric|min:1',
        ]);
        $m = Member::findOrFail($d['member_id']);
        if ($m->status !== 'active') {
            throw new BusinessException('Only active members can apply for loans.');
        }
        $loan = $this->svc->apply($m, LoanProduct::findOrFail($d['loan_product_id']), $d + ['channel' => 'branch']);

        return response()->json(['message' => "Application {$loan->loan_no} captured.", 'loan' => $loan], 201);
    }

    public function cancel(Loan $loan)
    {
        if (! in_array($loan->status, ['applied', 'appraised'])) {
            throw new BusinessException('Only unsubmitted applications can be cancelled.');
        }
        $loan->update(['status' => 'cancelled']);
        $this->svc->releaseGuarantors($loan, true);

        return $this->ok('Application cancelled');
    }

    // ------------------------------------------------------------- Guarantors & collateral

    public function addGuarantor(Request $r, Loan $loan)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'amount' => 'required|numeric|min:1']);
        if (! in_array($loan->status, ['applied', 'appraised'])) {
            throw new BusinessException('Guarantors can only be added before submission.');
        }

        return response()->json($this->svc->addGuarantor($loan, (int) $d['member_id'], (float) $d['amount']), 201);
    }

    /** Staff records a guarantor's acceptance/decline (e.g. signed form at the branch). */
    public function respondGuarantee(Request $r, LoanGuarantor $guarantor)
    {
        $d = $r->validate(['accept' => 'required|boolean']);

        return response()->json($this->svc->respondGuarantee($guarantor, (bool) $d['accept'], 'branch'));
    }

    public function removeGuarantor(LoanGuarantor $guarantor)
    {
        if (! in_array($guarantor->loan->status, ['applied', 'appraised'])) {
            throw new BusinessException('Guarantors cannot be removed after submission.');
        }
        if ($guarantor->status === 'accepted') {
            $guarantor->guarantor->account('deposit')?->decrement('pledged_amount', $guarantor->amount - $guarantor->released_amount);
        }
        $guarantor->delete();

        return $this->ok('Guarantor removed');
    }

    public function addCollateral(Request $r, Loan $loan)
    {
        $d = $r->validate(['type' => 'required|in:title_deed,logbook,fixed_deposit,other', 'description' => 'required|string', 'reference' => 'nullable|string', 'market_value' => 'required|numeric|min:0',
            'forced_sale_value' => 'required|numeric|min:0', 'fixed_deposit_id' => 'nullable|exists:fixed_deposits,id']);

        return response()->json(LoanCollateral::create($d + ['loan_id' => $loan->id]), 201);
    }

    // ------------------------------------------------------------- Appraisal & approval

    public function appraise(Request $r, Loan $loan)
    {
        $d = $r->validate(['amount_recommended' => 'nullable|numeric|min:1', 'period_months' => 'nullable|integer|min:1', 'officer_comments' => 'nullable|string',
            'gross_pay' => 'nullable|numeric|min:0', 'basic_pay' => 'nullable|numeric|min:0', 'net_pay' => 'nullable|numeric|min:0']);

        return response()->json($this->svc->appraise($loan, $d));
    }

    public function submit(Loan $loan)
    {
        $this->svc->submitForApproval($loan);

        return $this->ok('Loan submitted for approval.');
    }

    // ------------------------------------------------------------- Disbursement

    public function disburse(Request $r, Loan $loan)
    {
        $d = $r->validate(['channel' => 'required|in:fosa,mpesa,bank,third_party', 'bank_gl_id' => 'nullable|exists:gl_accounts,id', 'reference' => 'nullable|string', 'details' => 'nullable|string']);
        $loan = $this->svc->disburse($loan, $d['channel'], $d);

        return $this->ok($loan->status === 'disbursed' ? "Loan disbursed. Net KES ".number_format($loan->net_disbursed, 2) : 'M-Pesa disbursement initiated; the loan posts when Safaricom confirms.', ['loan' => $loan]);
    }

    // ------------------------------------------------------------- Repayment

    /** Direct repayment received in a bank/cash GL (teller cash goes through the teller module). */
    public function repay(Request $r, Loan $loan)
    {
        $d = $r->validate(['amount' => 'required|numeric|min:1', 'debit_gl_id' => 'required|exists:gl_accounts,id', 'reference' => 'required|string', 'date' => 'nullable|date']);
        if ($loan->status !== 'disbursed') {
            throw new BusinessException('Loan is not active.');
        }
        $j = app(AccountService::class)->receive(['member' => $loan->member, 'target' => 'loan', 'target_id' => $loan->id, 'amount' => $d['amount'], 'debit_gl' => (int) $d['debit_gl_id'],
            'channel' => 'bank', 'type' => 'LN-REPAY', 'reference' => $d['reference'], 'narration' => "Loan repayment {$loan->loan_no}", 'date' => $d['date'] ?? null]);

        return $this->ok("Repayment posted ({$j->journal_no})");
    }

    public function settlement(Loan $loan)
    {
        return response()->json($this->svc->settlement($loan));
    }

    /** Early full settlement: charge accrued interest and fee, then pay off from savings/deposits or a GL. */
    public function payoff(Request $r, Loan $loan)
    {
        $d = $r->validate(['source' => 'required|in:savings,gl', 'account_id' => 'required_if:source,savings|nullable|exists:accounts,id', 'debit_gl_id' => 'required_if:source,gl|nullable|exists:gl_accounts,id', 'reference' => 'nullable|string']);
        $s = $this->svc->settlement($loan);
        $this->svc->chargeAccruedToDate($loan);
        if ($s['early_repayment_fee'] > 0) {
            $this->svc->postInterest($loan->fresh(), $s['early_repayment_fee'], 'Early repayment fee');
        }
        $loan->refresh();
        $amount = $loan->totalOutstanding();
        $o = ['member' => $loan->member, 'target' => 'loan', 'target_id' => $loan->id, 'amount' => $amount, 'channel' => 'internal', 'type' => 'LN-PAYOFF', 'reference' => $d['reference'] ?? null, 'narration' => "Loan payoff {$loan->loan_no}"];
        if ($d['source'] === 'savings') {
            $acc = \App\Models\Account::findOrFail($d['account_id']);
            app(AccountService::class)->assertCanWithdraw($acc, $amount, 'transfer');
            $o += ['debit_gl' => $acc->glAccountId(), 'debit_account_id' => $acc->id];
        } else {
            $o['debit_gl'] = (int) $d['debit_gl_id'];
        }
        $j = app(AccountService::class)->receive($o);

        return $this->ok("Loan settled ({$j->journal_no})");
    }

    public function requestRestructure(Request $r, Loan $loan)
    {
        $d = $r->validate(['period' => 'required|integer|min:1|max:120', 'reason' => 'required|string']);
        if ($loan->status !== 'disbursed') {
            throw new BusinessException('Only active loans can be rescheduled.');
        }
        $this->approvals()->submit('loan_restructure', "Reschedule {$loan->loan_no} over {$d['period']} months: {$d['reason']}", ['loan_id' => $loan->id, 'member_id' => $loan->member_id, 'period' => $d['period']], (float) $loan->principal_balance, $loan, $loan->is_insider);

        return $this->ok('Rescheduling submitted for approval.');
    }

    public function recalculate(Loan $loan)
    {
        $this->svc->computeArrears($loan, Carbon::parse(business_date()));

        return response()->json($loan->fresh());
    }
}
