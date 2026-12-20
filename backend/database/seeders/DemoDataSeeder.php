<?php

namespace Database\Seeders;

use App\Models\ApprovalRequest;
use App\Models\Employer;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\MemberCategory;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ApprovalService;
use App\Services\LoanService;
use App\Services\MemberService;
use App\Services\MpesaService;
use Illuminate\Database\Seeder;

/**
 * Demo members and transactions created through the real business services
 * (registration -> M-Pesa fee -> maker-checker approval -> deposits -> loan -> disbursement -> repayment).
 */
class DemoDataSeeder extends Seeder
{
    protected function as(string $username): User
    {
        $u = User::where('username', $username)->firstOrFail();
        auth()->setUser($u);

        return $u;
    }

    /** Approve every pending request of a type through all its levels, using users holding the level roles. */
    protected function approveAll(string $type): void
    {
        $svc = app(ApprovalService::class);
        foreach (ApprovalRequest::where('type', $type)->where('status', 'pending')->get() as $r) {
            $guard = 0;
            while ($r->status === 'pending' && $guard++ < 5) {
                $checker = User::where('is_active', true)->get()->first(fn ($u) => $svc->canAct($r, $u) && ! $u->is_system_admin)
                    ?? User::where('is_active', true)->get()->first(fn ($u) => $svc->canAct($r, $u));
                if (! $checker) {
                    $this->command?->warn("No approver for {$r->title}");
                    break;
                }
                auth()->setUser($checker);
                $r = $svc->approve($r, $checker, 'Approved (demo data)');
            }
        }
    }

    public function run(): void
    {
        $mpesa = app(MpesaService::class);
        $tsc = Employer::where('code', 'TSC')->first();
        $chk = MemberCategory::where('code', 'CHK')->value('id');
        $dir = MemberCategory::where('code', 'DIR')->value('id');

        $people = [
            ['Wanjiru', 'Kamau', '23456781', 'female', '1985-03-12', '0711000001', 'Teacher', $tsc?->id, 'TSC1001', 85000, 52000, $chk],
            ['Otieno', 'Ochieng', '23456782', 'male', '1979-07-01', '0711000002', 'Teacher', $tsc?->id, 'TSC1002', 92000, 60000, $chk],
            ['Kiprono', 'Langat', '23456783', 'male', '1990-11-23', '0711000003', 'Civil Servant', $tsc?->id, 'TSC1003', 70000, 41000, $chk],
            ['Achieng', 'Atieno', '23456784', 'female', '1988-01-30', '0711000004', 'Nurse', null, null, null, null, $dir],
            ['Mwangi', 'Njoroge', '23456785', 'male', '1975-05-17', '0711000005', 'Business Person', null, null, null, null, $dir],
            ['Chebet', 'Kiptoo', '23456786', 'female', '1993-09-09', '0711000006', 'Farmer', null, null, null, null, $dir],
            ['Mutua', 'Musyoka', '23456787', 'male', '1982-12-02', '0711000007', 'Engineer', $tsc?->id, 'TSC1004', 120000, 75000, $chk],
            ['Akinyi', 'Odhiambo', '23456788', 'female', '1995-04-21', '0711000008', 'Teacher', $tsc?->id, 'TSC1005', 65000, 39000, $chk],
        ];

        $accounts = app(AccountService::class);

        // 1. Registration by customer service (maker)
        $this->as('service');
        foreach ($people as $i => [$first, $last, $idNo, $gender, $dob, $phone, $occ, $emp, $payroll, $gross, $net, $cat]) {
            if (Member::where('id_number', $idNo)->exists()) {
                continue;
            }
            $applicant = app(MemberService::class)->register([
                'first_name' => $first, 'last_name' => $last, 'id_type' => 'NID', 'id_number' => $idNo, 'kra_pin' => 'A00'.$idNo.'Z', 'gender' => $gender,
                'date_of_birth' => $dob, 'phone' => $phone, 'email' => strtolower($first).'@example.com', 'county' => 'Nairobi', 'occupation' => $occ,
                'member_type' => 'individual', 'category_id' => $cat, 'employer_id' => $emp, 'payroll_no' => $payroll, 'gross_salary' => $gross, 'net_salary' => $net,
                'monthly_contribution' => 2000, 'marketing_consent' => true,
                'nominees' => [['type' => 'nominee', 'name' => 'Nominee of '.$first, 'relationship' => 'Spouse', 'percentage' => 100, 'phone' => '0722000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)]],
            ]);
            // 2. Registration fee received at the bank (applicants have no FOSA account for the paybill yet)
            $accounts->receive(['member' => $applicant, 'target' => 'registration', 'amount' => 1000, 'debit_gl' => '1101', 'channel' => 'bank',
                'source' => 'bank', 'type' => 'REG-BANK', 'reference' => 'DEMO-REG-'.$idNo, 'narration' => 'Registration fee '.$first.' '.$last]);
        }

        // 3. Approval by the CEO (checker)
        $this->approveAll('member_registration');
        // Demo members joined two years ago so they meet loan membership-period rules
        Member::where('status', 'active')->update(['joined_date' => business_date()->copy()->subYears(2)]);

        // 4. Contributions: BOSA deposits and shares received at the bank; FOSA savings via
        //    M-Pesa Paybill using the FOSA savings account number as the account reference.
        $amounts = [[120000, 20000, 15000], [200000, 20000, 30000], [80000, 20000, 5000], [60000, 20000, 25000], [350000, 20000, 80000], [40000, 15000, 3000], [150000, 20000, 12000], [50000, 20000, 4000]];
        foreach (Member::where('status', 'active')->orderBy('id')->get() as $i => $m) {
            [$dep, $shr, $sav] = $amounts[$i] ?? [20000, 20000, 1000];
            if ($m->account('deposit')->balance > 0) {
                continue;
            }
            foreach (['deposit' => $dep, 'share' => $shr] as $target => $amount) {
                $accounts->receive(['member' => $m, 'target' => $target, 'amount' => $amount, 'debit_gl' => '1101', 'channel' => 'bank',
                    'source' => 'bank', 'type' => 'DEP-BANK', 'reference' => 'DEMO-'.$m->member_no.'-'.strtoupper($target), 'narration' => 'Bank deposit '.$m->member_no]);
            }
            if (is_dt_sacco() && ($fosa = $m->account('savings'))) {
                $mpesa->simulateC2b($fosa->account_no, $sav, $m->phone, strtoupper($m->full_name));
            }
        }
        // An unidentified payment lands in suspense for the allocation workflow
        $mpesa->simulateC2b('WRONGREF', 2500, '0799000999', 'UNKNOWN PAYER');

        // 5. A development loan with two guarantors, through appraisal and multi-level approval
        $members = Member::where('status', 'active')->orderBy('id')->get();
        $dev = LoanProduct::where('code', 'DEV')->first();
        $loans = app(LoanService::class);
        if ($members->count() >= 3 && ! $members[0]->loans()->exists()) {
            $this->as('credit');
            $loan = $loans->apply($members[0], $dev, ['amount' => 250000, 'period_months' => 24, 'purpose' => 'Development', 'repayment_method' => 'checkoff', 'disbursement_channel' => 'fosa',
                'guarantors' => [['member_id' => $members[1]->id, 'amount' => 80000], ['member_id' => $members[4]->id, 'amount' => 100000]]]);
            foreach ($loan->guarantors as $g) {
                $loans->respondGuarantee($g, true, 'app');
            }
            $loans->appraise($loan->fresh(), ['amount_recommended' => 250000, 'period_months' => 24, 'officer_comments' => 'Good repayment capacity; guarantors adequate.']);
            $loans->submitForApproval($loan->fresh());
            $this->approveAll('loan_approval');
            $this->as('creditmgr');
            $loans->disburse($loan->fresh(), 'fosa');

            // Emergency loan (below 100k: single-level approval)
            $this->as('credit');
            $emer = LoanProduct::where('code', 'EMER')->first();
            $l2 = $loans->apply($members[4], $emer, ['amount' => 60000, 'period_months' => 6, 'purpose' => 'Medical', 'repayment_method' => 'mpesa', 'disbursement_channel' => 'fosa']);
            $loans->appraise($l2->fresh(), ['amount_recommended' => 60000, 'period_months' => 6]);
            $loans->submitForApproval($l2->fresh());
            $this->approveAll('loan_approval');
            $this->as('creditmgr');
            $loans->disburse($l2->fresh(), 'fosa');

            // A repayment received over the counter
            $accounts->receive(['member' => $members[4], 'target' => 'loan', 'target_id' => $l2->id, 'amount' => 5000, 'debit_gl' => '1020', 'channel' => 'cash',
                'source' => 'teller', 'type' => 'LN-REPAY', 'reference' => 'DEMO-LN-'.$members[4]->member_no, 'narration' => 'Loan repayment '.$members[4]->member_no]);

            // A pending application for the approval inbox
            $this->as('credit');
            $l3 = $loans->apply($members[6], $dev, ['amount' => 90000, 'period_months' => 12, 'purpose' => 'School fees', 'guarantors' => [['member_id' => $members[6]->id, 'amount' => 90000]]]);
            $loans->appraise($l3->fresh(), []);
        }
        auth()->forgetUser();
    }
}
