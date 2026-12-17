<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\AccountHold;
use App\Models\ApprovalRequest;
use App\Models\ChargeWaiver;
use App\Models\CheckoffSchedule;
use App\Models\ContributionChange;
use App\Models\DividendRun;
use App\Models\FixedAsset;
use App\Models\FixedDeposit;
use App\Models\Journal;
use App\Models\Loan;
use App\Models\LoanWriteoff;
use App\Models\Member;
use App\Models\MemberExit;
use App\Models\MpesaB2cRequest;
use App\Models\MpesaTransaction;
use App\Models\BankReconciliation;
use App\Models\PaymentVoucher;
use App\Models\ProvisionRun;
use App\Models\Role;
use App\Models\ShareTransfer;
use App\Models\SmsCampaign;
use App\Models\TellerTransaction;
use App\Models\User;

/** What happens when each maker-checker request type is finally approved or rejected. */
class ApprovalHandlers
{
    public function approved(ApprovalRequest $r, User $checker): ?string
    {
        $p = $r->payload ?? [];

        return match ($r->type) {
            'setup_change' => $this->setup($p),
            'settings_change' => $this->settings($p),
            'role_permissions' => tap('Permissions updated', fn () => Role::findOrFail($p['role_id'])->permissions()->sync($p['permission_ids'])),
            'user_create', 'user_change' => $this->user($p),
            'journal' => app(PostingService::class)->post($p['journal'] + ['maker_id' => $r->maker_id, 'checker_id' => $checker->id, 'source' => 'manual'])->journal_no,
            'reversal' => app(PostingService::class)->reverse(Journal::findOrFail($p['journal_id']), $p['reason'])->journal_no,
            'payment_voucher' => $this->voucher(PaymentVoucher::findOrFail($p['voucher_id']), $checker),
            'member_registration' => app(MemberService::class)->approve(Member::findOrFail($r->subject_id))->member_no,
            'profile_change' => tap('Profile updated', fn () => app(MemberService::class)->applyProfileChange(Member::findOrFail($p['member_id']), $p['changes'])),
            'member_exit' => tap('Exit settled', fn () => app(MemberService::class)->settleExit(MemberExit::findOrFail($p['exit_id']))),
            'loan_approval' => tap('Loan approved', fn () => app(LoanService::class)->onApproved(Loan::findOrFail($p['loan_id']), $p['minute_ref'] ?? null)),
            'loan_restructure' => tap('Loan rescheduled', fn () => app(LoanService::class)->restructure(Loan::findOrFail($p['loan_id']), (int) $p['period'])),
            'loan_writeoff' => tap('Written off', fn () => app(CollectionsService::class)->executeWriteoff(LoanWriteoff::findOrFail($p['writeoff_id']))),
            'guarantor_recovery' => tap('Recovered', fn () => app(CollectionsService::class)->recoverFromGuarantors(Loan::findOrFail($p['loan_id']))),
            'deposit_offset' => tap('Offset', fn () => app(CollectionsService::class)->offsetFromDeposits(Loan::findOrFail($p['loan_id']), (float) $p['amount'])),
            'provision_run' => tap('Provisions posted', fn () => app(CollectionsService::class)->postProvisions(ProvisionRun::findOrFail($p['run_id']))),
            'suspense_allocation' => tap('Allocated', fn () => app(MpesaService::class)->allocateSuspense(MpesaTransaction::findOrFail($p['mpesa_transaction_id']), Member::findOrFail($p['member_id']), $p['target'], $p['target_id'] ?? null)),
            'mpesa_refund' => $this->mpesaRefund($p),
            'bank_suspense_allocation' => tap('Allocated', fn () => app(BankService::class)->allocateSuspense(\App\Models\BankStatementLine::findOrFail($p['line_id']), Member::findOrFail($p['member_id']), $p['target'], $p['target_id'] ?? null)),
            'bank_reconciliation' => tap('Approved', fn () => BankReconciliation::findOrFail($p['reconciliation_id'])->update(['status' => 'approved', 'approved_by' => $checker->id])),
            'mpesa_b2c' => tap('Sent to M-Pesa', fn () => app(MpesaService::class)->sendB2c(MpesaB2cRequest::findOrFail($p['b2c_id']))),
            'share_transfer' => $this->shareTransfer(ShareTransfer::findOrFail($p['transfer_id'])),
            'contribution_change' => $this->contribution(ContributionChange::findOrFail($p['change_id'])),
            'teller_withdrawal' => tap('Withdrawal posted', fn () => app(TellerService::class)->postWithdrawal(TellerTransaction::findOrFail($p['teller_tx_id']), $p['hold_id'] ?? null)),
            'till_difference' => tap('Signed off', fn () => \App\Models\TillSession::whereKey($p['session_id'])->update(['status' => 'closed', 'supervisor_id' => $checker->id])),
            'fd_rate_override' => tap('FD funded', fn () => app(FixedDepositService::class)->fundFromSavings(FixedDeposit::findOrFail($p['fd_id']))),
            'fd_break' => tap('FD broken', fn () => app(FixedDepositService::class)->breakDeposit(FixedDeposit::findOrFail($p['fd_id']))),
            'dividend_final' => $this->dividend(DividendRun::findOrFail($p['run_id'])),
            'charge_waiver' => tap('Waived', fn () => ChargeWaiver::whereKey($p['waiver_id'])->update(['status' => 'approved', 'approved_by' => $checker->id])),
            'sms_campaign' => $this->campaign(SmsCampaign::findOrFail($p['campaign_id'])),
            'checkoff_posting' => tap('Posted', fn () => app(CheckoffService::class)->post(CheckoffSchedule::findOrFail($p['schedule_id']))),
            'asset_disposal' => tap('Disposed', fn () => app(AssetService::class)->dispose(FixedAsset::findOrFail($p['asset_id']), (float) $p['proceeds'], (int) $p['receipt_gl'])),
            'asset_acquisition' => app(AssetService::class)->acquire($p['asset'], (int) $p['payment_gl'])->tag_no,
            'payroll_close' => app(PayrollService::class)->close(\App\Models\SalaryPeriod::findOrFail($p['period_id']), $p['remarks'] ?? null),
            default => throw new BusinessException("No handler for approval type '{$r->type}'."),
        };
    }

    public function rejected(ApprovalRequest $r, User $u, string $reason): void
    {
        $p = $r->payload ?? [];
        match ($r->type) {
            'member_registration' => Member::whereKey($r->subject_id)->update(['status' => 'rejected']),
            'loan_approval' => app(LoanService::class)->onRejected(Loan::findOrFail($p['loan_id']), $reason),
            'teller_withdrawal' => $this->releaseTeller($p),
            'mpesa_b2c' => $this->rejectB2c($p, $reason),
            'share_transfer' => ShareTransfer::whereKey($p['transfer_id'])->update(['status' => 'rejected']),
            'contribution_change' => ContributionChange::whereKey($p['change_id'])->update(['status' => 'rejected']),
            'payment_voucher' => PaymentVoucher::whereKey($p['voucher_id'])->update(['status' => 'rejected']),
            'charge_waiver' => ChargeWaiver::whereKey($p['waiver_id'])->update(['status' => 'rejected']),
            'member_exit' => MemberExit::whereKey($p['exit_id'])->update(['status' => 'notice']),
            'dividend_final' => DividendRun::whereKey($p['run_id'])->update(['status' => 'computed']),
            'loan_writeoff' => LoanWriteoff::whereKey($p['writeoff_id'])->update(['status' => 'rejected']),
            'fd_rate_override' => FixedDeposit::whereKey($p['fd_id'])->update(['status' => 'closed']),
            'payroll_close' => \App\Models\SalaryPeriod::whereKey($p['period_id'])->update(['status' => 'processed']),
            'user_create' => User::whereKey($p['user_id'] ?? 0)->where('is_active', false)->delete(),
            default => null,
        };
    }

    protected function setup(array $p): string
    {
        $data = $p['data'] ?? [];
        foreach ($data['__encrypted'] ?? [] as $field) {
            $data[$field] = array_map(fn ($v) => $v === '' || $v === null ? $v : decrypt($v), (array) $data[$field]);
        }
        unset($data['__encrypted']);
        $m = app(SetupResourceService::class)->apply($p['resource'], $p['op'], $p['id'] ?? null, $data);

        return ucfirst($p['op']).'d '.$p['resource'].($m ? " #{$m->getKey()}" : '');
    }

    protected function settings(array $p): string
    {
        $s = app(SettingsService::class);
        foreach ($p['values'] as $k => $v) {
            $s->set($k, $v);
        }

        return count($p['values']).' settings updated';
    }

    protected function user(array $p): string
    {
        $u = User::findOrFail($p['user_id']);
        if (isset($p['changes'])) {
            $roles = $p['changes']['role_ids'] ?? null;
            unset($p['changes']['role_ids']);
            $u->update($p['changes']);
            if ($roles !== null) {
                $u->roles()->sync($roles);
            }
        } else {
            $u->update(['is_active' => true]);
            if (! empty($p['role_ids'])) {
                $u->roles()->sync($p['role_ids']);
            }
        }

        return "User {$u->username} ".(isset($p['changes']) ? 'updated' : 'activated');
    }

    protected function voucher(PaymentVoucher $v, User $checker): string
    {
        $lines = [['gl' => $v->expense_gl_id, 'debit' => $v->amount], ['gl' => $v->payment_gl_id, 'credit' => $v->net_amount]];
        if ($v->wht_amount > 0) {
            $lines[] = ['gl' => '@wht_payable', 'credit' => $v->wht_amount];
        }
        $j = app(PostingService::class)->post(['narration' => "PV {$v->voucher_no} {$v->payee}: {$v->description}", 'source' => 'manual', 'type' => 'PV', 'reference' => $v->voucher_no, 'checker_id' => $checker->id, 'lines' => $lines]);
        $v->update(['status' => 'paid', 'journal_id' => $j->id]);

        return $j->journal_no;
    }

    protected function shareTransfer(ShareTransfer $t): string
    {
        $from = $t->fromMember->account('share');
        $to = $t->toMember->account('share');
        if (! $from || ! $to) {
            throw new BusinessException('Both members need share accounts.');
        }
        $lines = [
            ['gl' => $from->glAccountId(), 'debit' => $t->amount, 'account_id' => $from->id, 'member_id' => $t->from_member_id, 'narration' => "Share transfer to {$t->toMember->member_no}"],
            ['gl' => $to->glAccountId(), 'credit' => $t->amount, 'account_id' => $to->id, 'member_id' => $t->to_member_id, 'narration' => "Share transfer from {$t->fromMember->member_no}"],
        ];
        if ($t->fee > 0) {
            $sav = $t->fromMember->account('savings');
            $p = $from->productModel();
            $lines[] = $sav ? ['gl' => $sav->glAccountId(), 'debit' => $t->fee, 'account_id' => $sav->id, 'member_id' => $t->from_member_id, 'narration' => 'Share transfer fee']
                : ['gl' => '@member_refunds_payable', 'debit' => $t->fee, 'member_id' => $t->from_member_id];
            $lines[] = ['gl' => $p->fee_income_gl_id ?? '@registration_income', 'credit' => $t->fee, 'narration' => 'Share transfer fee'];
        }
        $j = app(PostingService::class)->post(['narration' => "Share transfer {$t->fromMember->member_no} -> {$t->toMember->member_no}", 'source' => 'system', 'type' => 'SHR-TRF', 'lines' => $lines]);
        $t->update(['status' => 'approved', 'journal_id' => $j->id]);

        return $j->journal_no;
    }

    protected function contribution(ContributionChange $c): string
    {
        $c->update(['status' => 'approved']);
        $c->member->update(['monthly_contribution' => $c->new_amount]);

        return 'Contribution updated';
    }

    protected function dividend(DividendRun $run): string
    {
        $run->update(['status' => 'approved']);
        app(DividendService::class)->post($run);

        return 'Dividend declared and posted';
    }

    protected function campaign(SmsCampaign $c): string
    {
        $seg = $c->segment ?? [];
        $q = Member::query()->whereIn('status', ['active', 'dormant'])->where('marketing_consent', true)
            ->when($seg['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($seg['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v));
        $n = 0;
        foreach ($q->cursor() as $m) {
            app(SmsService::class)->send($m->phone, str_replace('{Name}', $m->first_name, $c->message), 'campaign', $m->id, false, $c->id);
            $n++;
        }
        $c->update(['status' => 'sent', 'recipients' => $n]);

        return "Sent to {$n} members";
    }

    protected function mpesaRefund(array $p): string
    {
        $tx = MpesaTransaction::findOrFail($p['mpesa_transaction_id']);
        if ($p['method'] === 'reversal') {
            app(MpesaService::class)->reversal($tx, 'Non-member payment refund');

            return 'Reversal requested';
        }
        $phone = normalize_phone($tx->msisdn);
        $b =\App\Models\MpesaB2cRequest::create(['internal_ref' => 'B2C'.strtoupper(\Illuminate\Support\Str::random(8)), 'originator_type' => 'refund', 'originator_id' => $tx->id,
            'phone' => $phone, 'amount' => $tx->amount, 'status' => 'queued']);
        $tx->update(['status' => 'refunded']);
        app(MpesaService::class)->sendB2c($b);

        return 'Refund sent';
    }

    protected function releaseTeller(array $p): void
    {
        app(AccountService::class)->releaseHold(AccountHold::find($p['hold_id'] ?? 0));
        TellerTransaction::whereKey($p['teller_tx_id'])->update(['status' => 'reversed']);
    }

    protected function rejectB2c(array $p, string $reason): void
    {
        $b = MpesaB2cRequest::find($p['b2c_id']);
        if (! $b) {
            return;
        }
        $b->update(['status' => 'failed', 'result_desc' => 'Rejected: '.$reason]);
        app(AccountService::class)->releaseHold(AccountHold::find($b->hold_id ?? 0));
        if ($b->originator_type === 'loan_disbursement') {
            Loan::whereKey($b->originator_id)->update(['status' => 'approved']);
        }
    }
}
