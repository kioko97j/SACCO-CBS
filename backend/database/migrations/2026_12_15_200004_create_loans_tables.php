<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 8 Loans & Guarantors, Module 9 Collections & Provisioning, Module 10 Check-off schedules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('segment')->default('BOSA'); // BOSA, FOSA
            $t->string('product_kind')->default('normal'); // normal, emergency, school_fees, instant_mobile, salary_advance, asset, topup, business
            $t->json('eligible_categories')->nullable();
            $t->json('purpose_codes')->nullable();
            $t->date('active_from')->nullable();
            $t->date('active_to')->nullable();
            $t->decimal('min_amount', 18, 2)->default(1000);
            $t->decimal('max_amount', 18, 2)->default(5000000);
            $t->decimal('deposit_multiplier', 6, 2)->default(3);
            $t->decimal('single_obligor_percent', 6, 2)->nullable();
            $t->unsignedSmallInteger('min_period')->default(1);
            $t->unsignedSmallInteger('max_period')->default(72);
            $t->unsignedSmallInteger('grace_period')->default(0);
            $t->decimal('interest_rate', 8, 4)->default(12); // p.a.
            $t->string('rate_basis')->default('annual'); // annual, monthly
            $t->string('interest_method')->default('reducing'); // reducing, flat, amortised
            $t->string('interest_timing')->default('monthly'); // monthly, upfront, daily
            $t->string('repayment_frequency')->default('monthly');
            $t->unsignedTinyInteger('due_day')->nullable();
            $t->json('repayment_channels')->nullable();
            $t->json('allocation_order')->nullable(); // ["penalty","insurance","interest","principal"]
            $t->string('overpayment_handling')->default('prepay'); // prepay, advance
            // Eligibility
            $t->unsignedSmallInteger('min_membership_months')->default(6);
            $t->boolean('require_full_shares')->default(true);
            $t->unsignedSmallInteger('min_deposit_age_months')->default(0);
            $t->boolean('block_if_arrears')->default(true);
            $t->unsignedSmallInteger('max_running_loans')->default(3);
            $t->unsignedSmallInteger('max_age_years')->nullable();
            $t->boolean('crb_check')->default(false);
            $t->decimal('affordability_ratio', 6, 4)->nullable(); // e.g. 0.3333 (one-third rule)
            // Security
            $t->boolean('requires_guarantors')->default(true);
            $t->unsignedSmallInteger('min_guarantors')->default(2);
            $t->unsignedSmallInteger('max_guarantors')->default(6);
            $t->boolean('self_guarantee')->default(true);
            $t->json('collateral_types')->nullable();
            $t->boolean('allow_fd_lien')->default(false);
            // Charges & penalties
            $t->json('charge_codes')->nullable(); // ["LN-PROC","LN-INS"]
            $t->string('charges_mode')->default('upfront'); // upfront, capitalised
            $t->decimal('insurance_rate', 8, 4)->default(0);
            $t->decimal('penalty_rate', 8, 4)->default(0); // % of arrears per month
            $t->unsignedSmallInteger('penalty_grace_days')->default(7);
            $t->decimal('penalty_cap', 18, 2)->nullable();
            // Top-up
            $t->boolean('allow_topup')->default(true);
            $t->decimal('topup_min_repaid_percent', 6, 2)->default(50);
            $t->string('topup_charge_code')->nullable();
            // Disbursement & approval
            $t->json('disbursement_channels')->nullable(); // ["fosa","mpesa","bank","third_party"]
            $t->string('approval_workflow')->default('loan_approval');
            // Credit scoring (mobile loans)
            $t->unsignedSmallInteger('min_score')->nullable();
            $t->decimal('score_limit_percent', 6, 2)->nullable();
            // GLs
            $t->unsignedBigInteger('principal_gl_id');
            $t->unsignedBigInteger('interest_receivable_gl_id');
            $t->unsignedBigInteger('interest_income_gl_id');
            $t->unsignedBigInteger('penalty_income_gl_id');
            $t->unsignedBigInteger('fee_income_gl_id')->nullable();
            $t->unsignedBigInteger('insurance_payable_gl_id')->nullable();
            $t->unsignedBigInteger('provision_gl_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('loans', function (Blueprint $t) {
            $t->id();
            $t->string('loan_no')->unique();
            $t->foreignId('member_id')->constrained();
            $t->foreignId('loan_product_id')->constrained();
            $t->string('channel')->default('branch'); // branch, app, ussd, portal
            $t->string('purpose')->nullable();
            $t->decimal('amount_applied', 18, 2);
            $t->decimal('amount_recommended', 18, 2)->nullable();
            $t->decimal('amount_approved', 18, 2)->nullable();
            $t->unsignedSmallInteger('period_months');
            $t->decimal('interest_rate', 8, 4);
            $t->string('interest_method');
            $t->string('repayment_method')->default('checkoff'); // checkoff, mpesa, standing_order, salary
            $t->decimal('installment_amount', 18, 2)->default(0);
            $t->decimal('max_eligible', 18, 2)->default(0);
            $t->json('appraisal')->nullable();
            $t->text('officer_comments')->nullable();
            $t->string('committee_minute_ref')->nullable();
            $t->string('status')->default('applied'); // applied, appraised, pending_approval, approved, offer_accepted, disbursed, closed, rejected, written_off, cancelled
            $t->boolean('is_insider')->default(false);
            $t->boolean('is_restructured')->default(false);
            $t->unsignedBigInteger('topup_of_loan_id')->nullable();
            $t->decimal('topup_cleared_amount', 18, 2)->default(0);
            $t->string('disbursement_channel')->nullable(); // fosa, mpesa, bank, third_party
            $t->string('disbursement_details')->nullable();
            $t->decimal('charges_deducted', 18, 2)->default(0);
            $t->decimal('net_disbursed', 18, 2)->default(0);
            $t->date('application_date');
            $t->date('approval_date')->nullable();
            $t->date('disbursement_date')->nullable();
            $t->date('first_due_date')->nullable();
            $t->date('maturity_date')->nullable();
            $t->date('closed_date')->nullable();
            $t->decimal('principal_balance', 18, 2)->default(0);
            $t->decimal('interest_balance', 18, 2)->default(0);
            $t->decimal('penalty_balance', 18, 2)->default(0);
            $t->decimal('insurance_balance', 18, 2)->default(0);
            $t->decimal('advance_balance', 18, 2)->default(0);
            $t->decimal('interest_in_suspense', 18, 2)->default(0);
            $t->decimal('arrears_amount', 18, 2)->default(0);
            $t->unsignedInteger('days_in_arrears')->default(0);
            $t->string('risk_class')->default('performing');
            $t->decimal('provision_amount', 18, 2)->default(0);
            $t->date('last_payment_date')->nullable();
            $t->unsignedBigInteger('officer_id')->nullable();
            $t->unsignedBigInteger('recovery_officer_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'risk_class']);
        });

        Schema::create('loan_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('installment_no');
            $t->date('due_date');
            $t->decimal('opening_balance', 18, 2)->default(0);
            $t->decimal('principal_due', 18, 2);
            $t->decimal('interest_due', 18, 2);
            $t->decimal('total_due', 18, 2);
            $t->decimal('principal_paid', 18, 2)->default(0);
            $t->decimal('interest_paid', 18, 2)->default(0);
            $t->boolean('interest_charged')->default(false);
            $t->string('status')->default('pending'); // pending, partial, paid
            $t->date('paid_date')->nullable();
            $t->timestamps();
        });

        Schema::create('loan_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained();
            $t->unsignedBigInteger('journal_id')->nullable()->index();
            $t->date('transaction_date');
            $t->string('type'); // disbursement, interest, penalty, repayment, writeoff, offset, topup_clear, reversal, insurance, charge
            $t->string('description');
            $t->decimal('amount', 18, 2);
            $t->decimal('principal', 18, 2)->default(0);
            $t->decimal('interest', 18, 2)->default(0);
            $t->decimal('penalty', 18, 2)->default(0);
            $t->decimal('insurance', 18, 2)->default(0);
            $t->decimal('balance_after', 18, 2)->default(0);
            $t->string('channel')->nullable();
            $t->string('reference')->nullable();
            $t->timestamps();
        });

        Schema::create('loan_guarantors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('guarantor_member_id')->constrained('members');
            $t->decimal('amount', 18, 2);
            $t->decimal('released_amount', 18, 2)->default(0);
            $t->decimal('recovered_amount', 18, 2)->default(0);
            $t->string('status')->default('pending'); // pending, accepted, declined, released, substituted, recovered
            $t->string('response_channel')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });

        Schema::create('loan_collaterals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $t->string('type'); // title_deed, logbook, fixed_deposit, other
            $t->string('description');
            $t->decimal('market_value', 18, 2)->default(0);
            $t->decimal('forced_sale_value', 18, 2)->default(0);
            $t->string('reference')->nullable();
            $t->unsignedBigInteger('fixed_deposit_id')->nullable();
            $t->timestamps();
        });

        Schema::create('guarantor_settings', function (Blueprint $t) {
            $t->id();
            $t->string('max_exposure_rule')->default('free_deposits'); // free_deposits, multiple
            $t->decimal('exposure_multiple', 6, 2)->default(1);
            $t->decimal('min_guarantee', 18, 2)->default(1000);
            $t->unsignedSmallInteger('max_guarantees')->default(5);
            $t->json('acceptance_channels')->nullable();
            $t->string('release_rule')->default('proportional'); // proportional, full_repayment
            $t->boolean('allow_substitution')->default(true);
            $t->timestamps();
        });

        // Module 9
        Schema::create('provisioning_classes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique(); // performing, watch, substandard, doubtful, loss
            $t->string('name');
            $t->unsignedInteger('min_days');
            $t->unsignedInteger('max_days')->nullable();
            $t->decimal('provision_percent', 6, 2);
            $t->string('action')->nullable();
            $t->boolean('notify_member')->default(false);
            $t->boolean('notify_guarantors')->default(false);
            $t->boolean('suspend_interest')->default(false);
            $t->unsignedBigInteger('escalation_role_id')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->date('effective_date')->nullable();
            $t->timestamps();
        });

        Schema::create('loan_class_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained();
            $t->date('date');
            $t->string('from_class');
            $t->string('to_class');
            $t->unsignedInteger('days_in_arrears');
            $t->timestamps();
        });

        Schema::create('recovery_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained();
            $t->unsignedBigInteger('officer_id');
            $t->string('action_type'); // call, visit, sms, demand_letter, promise_to_pay, guarantor_notice, legal
            $t->text('notes')->nullable();
            $t->date('promise_date')->nullable();
            $t->decimal('promise_amount', 18, 2)->nullable();
            $t->string('promise_status')->nullable(); // open, kept, broken
            $t->timestamps();
        });

        Schema::create('provision_runs', function (Blueprint $t) {
            $t->id();
            $t->date('run_date');
            $t->decimal('required_total', 18, 2)->default(0);
            $t->decimal('existing_total', 18, 2)->default(0);
            $t->decimal('movement', 18, 2)->default(0);
            $t->json('summary')->nullable();
            $t->string('status')->default('draft'); // draft, posted
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('loan_writeoffs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained();
            $t->decimal('principal', 18, 2);
            $t->decimal('interest', 18, 2)->default(0);
            $t->string('board_resolution')->nullable();
            $t->string('status')->default('proposed'); // proposed, approved, posted, rejected
            $t->decimal('recovered', 18, 2)->default(0);
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
        });

        // Module 10: Check-off schedules
        Schema::create('checkoff_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employer_id')->constrained();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->string('type'); // expected, actual
            $t->decimal('total_amount', 18, 2)->default(0);
            $t->decimal('bank_receipt_amount', 18, 2)->nullable();
            $t->string('bank_reference')->nullable();
            $t->string('status')->default('draft'); // draft, uploaded, matched, pending_approval, posted
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('checkoff_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('checkoff_schedule_id')->constrained()->cascadeOnDelete();
            $t->string('payroll_no')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->string('deduction_code')->nullable();
            $t->string('target_type')->nullable(); // DEP, SHR, LN, SAV, REG
            $t->unsignedBigInteger('target_id')->nullable(); // loan id/account id
            $t->decimal('expected_amount', 18, 2)->default(0);
            $t->decimal('actual_amount', 18, 2)->default(0);
            $t->decimal('variance', 18, 2)->default(0);
            $t->string('status')->default('pending'); // matched, unmatched, variance, posted
            $t->string('variance_reason')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['checkoff_lines', 'checkoff_schedules', 'loan_writeoffs', 'provision_runs', 'recovery_actions', 'loan_class_history', 'provisioning_classes', 'guarantor_settings', 'loan_collaterals', 'loan_guarantors', 'loan_transactions', 'loan_schedules', 'loans', 'loan_products'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
