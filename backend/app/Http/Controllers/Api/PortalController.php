<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\ChannelSession;
use App\Models\ChannelUser;
use App\Models\Loan;
use App\Models\LoanGuarantor;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\AccountService;
use App\Services\LoanService;
use App\Services\MpesaService;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Module 14: member self-service API used by the member portal and mobile app.
 * Identity = ChannelUser (registered phone + PIN), activated with an SMS OTP.
 */
class PortalController extends Controller
{
    protected function member(): Member
    {
        return request()->user()->member;
    }

    protected function log(string $action, ?Member $m = null, array $data = [], string $status = 'ok', string $channel = 'portal'): void
    {
        ChannelSession::create(['member_id' => $m?->id, 'channel' => $channel, 'phone' => $m?->phone, 'action' => $action, 'status' => $status, 'data' => $data ?: null, 'ip_address' => request()->ip()]);
    }

    protected function findMember(string $id): ?Member
    {
        $phone = normalize_phone($id);

        return Member::where('member_no', $id)->orWhere('id_number', $id)->when($phone, fn ($q) => $q->orWhere('phone', $phone))->first();
    }

    // ------------------------------------------------------------- Enrolment and login

    /** Step 1: member number / ID / phone -> OTP to the registered phone. */
    public function requestOtp(Request $r)
    {
        $d = $r->validate(['identifier' => 'required|string']);
        $m = $this->findMember($d['identifier']);
        if (! $m || $m->status !== 'active') {
            throw new BusinessException('No active membership found. Visit a branch to register.');
        }
        if (! setting('channels.self_registration', true)) {
            throw new BusinessException('Self-registration is disabled. Visit a branch to activate digital channels.');
        }
        $cu = ChannelUser::firstOrCreate(['member_id' => $m->id], ['phone' => $m->phone, 'status' => 'pending']);
        if ($cu->status === 'blocked') {
            throw new BusinessException('Your digital access is blocked. Contact the SACCO.');
        }
        $otp = (string) random_int(100000, 999999);
        $cu->update(['otp_code' => Hash::make($otp), 'otp_expires_at' => now()->addMinutes(10), 'phone' => $m->phone]);
        app(SmsService::class)->send($m->phone, "Your ".setting('institution.short_name', 'SACCO')." verification code is {$otp}. Do not share it with anyone.", 'otp', $m->id);
        $this->log('otp_requested', $m);
        $masked = substr($m->phone, 0, 6).'***'.substr($m->phone, -2);

        return response()->json(['message' => "A verification code has been sent to {$masked}.", 'member_no' => $m->member_no]
            + (app()->isLocal() && setting('mpesa.simulation_mode', true) ? ['dev_otp' => $otp] : []));
    }

    /** Step 2: OTP + new 4-digit PIN activates the account. */
    public function activate(Request $r)
    {
        $d = $r->validate(['identifier' => 'required|string', 'otp' => 'required|string', 'pin' => 'required|digits:4|confirmed', 'device_id' => 'nullable|string']);
        $m = $this->findMember($d['identifier']) ?? throw new BusinessException('Member not found.');
        $cu = ChannelUser::where('member_id', $m->id)->firstOrFail();
        if (! $cu->otp_code || $cu->otp_expires_at?->isPast() || ! Hash::check($d['otp'], $cu->otp_code)) {
            throw new BusinessException('Invalid or expired verification code.');
        }
        if (in_array($d['pin'], ['0000', '1111', '1234', '4321', substr((string) $m->id_number, -4)])) {
            throw new BusinessException('Choose a less predictable PIN.');
        }
        $cu->update(['pin_hash' => Hash::make($d['pin']), 'status' => 'active', 'otp_code' => null, 'otp_expires_at' => null, 'failed_attempts' => 0, 'device_id' => $d['device_id'] ?? null]);
        $this->log('activated', $m);

        return $this->ok('Digital banking activated. You can now log in with your PIN.');
    }

    public function login(Request $r)
    {
        $d = $r->validate(['identifier' => 'required|string', 'pin' => 'required|digits:4', 'channel' => 'nullable|in:portal,app']);
        $m = $this->findMember($d['identifier']);
        $cu = $m ? ChannelUser::where('member_id', $m->id)->first() : null;
        if (! $cu || $cu->status !== 'active' || ! $cu->pin_hash) {
            throw new BusinessException('Invalid credentials or digital banking not activated.');
        }
        if (! Hash::check($d['pin'], $cu->pin_hash)) {
            $max = (int) setting('channels.max_pin_attempts', 3);
            $cu->increment('failed_attempts');
            if ($cu->failed_attempts >= $max) {
                $cu->update(['status' => 'blocked']);
                $this->log('blocked', $m, [], 'failed');
                throw new BusinessException('Too many wrong PIN attempts. Your access is blocked; contact the SACCO.');
            }
            $this->log('login_failed', $m, [], 'failed');
            throw new BusinessException('Invalid credentials. '.($max - $cu->failed_attempts).' attempt(s) left.');
        }
        $cu->update(['failed_attempts' => 0, 'last_login_at' => now(), 'last_channel' => $d['channel'] ?? 'portal']);
        $cu->tokens()->delete();
        $token = $cu->createToken('member', ['member'])->plainTextToken;
        $this->log('login', $m);

        return response()->json(['token' => $token, 'member' => ['id' => $m->id, 'member_no' => $m->member_no, 'name' => $m->full_name, 'phone' => $m->phone],
            'institution' => ['name' => setting('institution.name'), 'short_name' => setting('institution.short_name'), 'paybill' => setting('mpesa.paybill_display'), 'fosa' => is_dt_sacco()]]);
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return $this->ok('Logged out');
    }

    public function changePin(Request $r)
    {
        $d = $r->validate(['current_pin' => 'required|digits:4', 'pin' => 'required|digits:4|confirmed|different:current_pin']);
        $cu = $r->user();
        if (! Hash::check($d['current_pin'], $cu->pin_hash)) {
            throw new BusinessException('Current PIN is incorrect.');
        }
        $cu->update(['pin_hash' => Hash::make($d['pin'])]);

        return $this->ok('PIN changed');
    }

    protected function verifyPin(Request $r): void
    {
        if (! Hash::check((string) $r->input('pin'), $r->user()->pin_hash)) {
            throw new BusinessException('Incorrect PIN.');
        }
    }

    // ------------------------------------------------------------- Self-service views

    public function me()
    {
        $m = $this->member()->load('branch:id,name', 'employer:id,name', 'nominees');
        $accounts = $m->accounts()->where('status', '!=', 'closed')->get()->append(['available_balance', 'product_name']);
        $loans = $m->loans()->with('product:id,name')->whereIn('status', ['applied', 'appraised', 'pending_approval', 'approved', 'offer_accepted', 'disbursed'])->get()
            ->map(fn ($l) => $l->toArray() + ['total_outstanding' => $l->totalOutstanding(), 'next_due' => $l->schedules()->where('status', '!=', 'paid')->orderBy('due_date')->first()]);

        return response()->json([
            'member' => $m->only(['id', 'member_no', 'first_name', 'middle_name', 'last_name', 'phone', 'email', 'status', 'joined_date', 'monthly_contribution']) + ['full_name' => $m->full_name, 'branch' => $m->branch?->name, 'employer' => $m->employer?->name],
            'accounts' => $accounts, 'loans' => $loans,
            'guarantee_requests' => LoanGuarantor::where('guarantor_member_id', $m->id)->where('status', 'pending')->with('loan:id,loan_no,member_id,amount_applied', 'loan.member:id,first_name,last_name')->get(),
            'guarantees' => LoanGuarantor::where('guarantor_member_id', $m->id)->where('status', 'accepted')->with('loan:id,loan_no,member_id,status,principal_balance', 'loan.member:id,first_name,last_name')->get(),
            'fixed_deposits' => $m->fixedDeposits()->with('product:id,name')->whereIn('status', ['active', 'pending'])->get(),
            'paybill' => setting('mpesa.paybill_display'),
        ]);
    }

    public function statement(Request $r, Account $account)
    {
        abort_unless($account->member_id === $this->member()->id, 404);
        $from = $r->query('from', business_date()->copy()->subMonths(3)->toDateString());

        return response()->json(['account' => $account->append(['available_balance', 'product_name']),
            'transactions' => $account->transactions()->where('transaction_date', '>=', $from)->orderByDesc('id')->limit(500)->get()]);
    }

    public function loan(Loan $loan)
    {
        abort_unless($loan->member_id === $this->member()->id, 404);

        return response()->json($loan->load('product:id,name', 'schedules', 'guarantors.guarantor:id,first_name,last_name')->toArray()
            + ['transactions' => $loan->transactions()->orderByDesc('id')->get(), 'total_outstanding' => $loan->totalOutstanding()]);
    }

    /** Products offered on digital channels: instant mobile loans plus codes in channels.self_service_products. */
    protected function selfService()
    {
        $codes = array_filter(array_map('trim', explode(',', (string) setting('channels.self_service_products', ''))));

        return LoanProduct::where('is_active', true)->where(fn ($q) => $q->where('product_kind', 'instant_mobile')->orWhereIn('code', $codes));
    }

    public function loanProducts()
    {
        return response()->json($this->selfService()->get(['id', 'code', 'name', 'interest_rate', 'interest_method', 'min_amount', 'max_amount', 'min_period', 'max_period', 'product_kind', 'requires_guarantors', 'min_guarantors']));
    }

    public function eligibility(Request $r, LoanService $loans)
    {
        $p = $this->selfService()->findOrFail($r->validate(['loan_product_id' => 'required|integer'])['loan_product_id']);

        return response()->json($loans->eligibility($this->member(), $p));
    }

    public function applyLoan(Request $r, LoanService $loans)
    {
        $this->verifyPin($r);
        $d = $r->validate(['loan_product_id' => 'required|integer', 'amount' => 'required|numeric|min:1', 'period_months' => 'required|integer|min:1', 'purpose' => 'nullable|string',
            'guarantors' => 'array', 'guarantors.*.member_no' => 'required|string', 'guarantors.*.amount' => 'required|numeric|min:1']);
        $p = $this->selfService()->findOrFail($d['loan_product_id']);
        $d['guarantors'] = collect($d['guarantors'] ?? [])->map(function ($g) {
            $gm = Member::where('member_no', $g['member_no'])->first() ?? throw new BusinessException("Guarantor {$g['member_no']} not found.");

            return ['member_id' => $gm->id, 'amount' => $g['amount']];
        })->all();
        $loan = $loans->apply($this->member(), $p, $d + ['channel' => request()->user()->last_channel ?? 'portal', 'repayment_method' => 'mpesa', 'disbursement_channel' => is_dt_sacco() ? 'fosa' : 'mpesa']);
        $this->log('loan_apply', $this->member(), ['loan_no' => $loan->loan_no, 'amount' => $d['amount']]);

        return response()->json(['message' => $loan->status === 'disbursed' || $loan->status === 'offer_accepted' ? 'Loan approved and being disbursed to your M-Pesa.' : "Application {$loan->loan_no} received.", 'loan' => $loan], 201);
    }

    public function respondGuarantee(Request $r, LoanGuarantor $guarantee, LoanService $loans)
    {
        abort_unless($guarantee->guarantor_member_id === $this->member()->id, 404);
        $this->verifyPin($r);
        $loans->respondGuarantee($guarantee, $r->boolean('accept'), 'portal');

        return $this->ok($r->boolean('accept') ? 'Guarantee accepted' : 'Guarantee declined');
    }

    /** Deposit / repay via STK Push to the member's phone. */
    public function stkPush(Request $r, MpesaService $mpesa)
    {
        $d = $r->validate(['target' => 'required|in:share,deposit,savings,account,loan,default', 'target_id' => 'nullable|integer', 'amount' => 'required|numeric|min:1', 'phone' => 'nullable|string']);
        $m = $this->member();
        if (in_array($d['target'], ['account', 'loan']) && $d['target_id']) {
            $owner = $d['target'] === 'loan' ? Loan::find($d['target_id'])?->member_id : Account::find($d['target_id'])?->member_id;
            abort_unless($owner === $m->id, 404);
        }
        $req = $mpesa->stkPush($m, $d['target'], $d['target_id'] ?? null, (float) $d['amount'], $d['phone'] ?? null, 'portal');
        $this->log('stk_push', $m, ['amount' => $d['amount'], 'target' => $d['target']]);

        return $this->ok('Check your phone and enter your M-Pesa PIN to complete the payment.', ['request' => $req->fresh()]);
    }

    /** Withdraw from FOSA savings to the registered M-Pesa number. */
    public function withdraw(Request $r, MpesaService $mpesa)
    {
        $this->verifyPin($r);
        $d = $r->validate(['account_id' => 'required|integer', 'amount' => 'required|numeric|min:10']);
        $acc = Account::where('member_id', $this->member()->id)->where('product_type', 'savings')->findOrFail($d['account_id']);
        $b = $mpesa->requestB2c(['member' => $this->member(), 'account' => $acc, 'amount' => (float) $d['amount'], 'originator_type' => 'withdrawal', 'remarks' => 'App withdrawal',
            'needs_approval' => $d['amount'] > (float) setting('mpesa.b2c_approval_threshold', 300000)]);
        $this->log('withdraw', $this->member(), ['amount' => $d['amount']]);

        return $this->ok($b->status === 'awaiting_approval' ? 'Large withdrawal received; it will be sent after approval.' : 'Withdrawal is being sent to your M-Pesa.', ['request' => $b->fresh()]);
    }

    /** Move money from savings to shares, deposits, another own account or a loan. */
    public function transfer(Request $r, AccountService $accounts)
    {
        $this->verifyPin($r);
        $d = $r->validate(['from_account_id' => 'required|integer', 'target' => 'required|in:share,deposit,account,loan', 'target_id' => 'nullable|integer', 'amount' => 'required|numeric|min:1']);
        $m = $this->member();
        $from = Account::where('member_id', $m->id)->where('product_type', 'savings')->findOrFail($d['from_account_id']);
        if ($d['target'] === 'loan') {
            abort_unless(Loan::where('member_id', $m->id)->whereKey($d['target_id'])->exists(), 404);
        }
        if ($d['target'] === 'account') {
            abort_unless(Account::where('member_id', $m->id)->whereKey($d['target_id'])->exists(), 404);
        }
        $accounts->assertCanWithdraw($from, (float) $d['amount'], 'transfer');
        $j = $accounts->receive(['member' => $m, 'target' => $d['target'], 'target_id' => $d['target_id'] ?? null, 'amount' => $d['amount'], 'debit_gl' => $from->glAccountId(),
            'debit_account_id' => $from->id, 'channel' => 'app', 'type' => 'TRF', 'narration' => "App transfer from {$from->account_no}"]);
        $this->log('transfer', $m, ['amount' => $d['amount'], 'target' => $d['target']]);

        return $this->ok("Transfer successful ({$j->journal_no})");
    }
}
