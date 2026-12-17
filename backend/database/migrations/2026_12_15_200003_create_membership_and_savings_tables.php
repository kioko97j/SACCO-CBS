<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 3 Membership, Module 4 Share Capital, Module 5 BOSA Deposits,
 * Module 6 FOSA Savings, Module 7 Fixed Deposits, Module 10 employers (check-off master).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employers', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('contact_person')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('remittance_bank_account')->nullable();
            $t->unsignedTinyInteger('payroll_cutoff_day')->default(15);
            $t->unsignedTinyInteger('remittance_due_day')->default(10);
            $t->unsignedSmallInteger('late_remittance_days')->default(15);
            $t->unsignedBigInteger('clearing_gl_id')->nullable();
            $t->json('schedule_format')->nullable(); // column mapping {payroll_no, name, code, amount}
            $t->json('deduction_codes')->nullable(); // {"1234":"DEP","1235":"LN","1236":"SHR"}
            $t->string('variance_handling')->default('suspense'); // suspense, priority, refund, fosa
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('member_categories', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('type')->default('checkoff'); // checkoff, direct, diaspora, staff
            $t->decimal('min_monthly_deposit', 18, 2)->default(0);
            $t->unsignedSmallInteger('min_shares')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('members', function (Blueprint $t) {
            $t->id();
            $t->string('member_no')->nullable()->unique();
            $t->string('member_type')->default('individual'); // individual, joint, group, corporate, junior
            $t->unsignedBigInteger('category_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('group_name')->nullable(); // for group/corporate
            $t->string('id_type')->default('national_id');
            $t->string('id_number')->index();
            $t->string('kra_pin')->nullable()->index();
            $t->date('date_of_birth')->nullable();
            $t->string('gender', 10)->nullable();
            $t->string('marital_status')->nullable();
            $t->string('phone')->index(); // 2547XXXXXXXX
            $t->string('alt_phone')->nullable();
            $t->string('email')->nullable();
            $t->string('postal_address')->nullable();
            $t->string('physical_address')->nullable();
            $t->string('county')->nullable();
            $t->string('occupation')->nullable();
            $t->unsignedBigInteger('employer_id')->nullable()->index();
            $t->string('payroll_no')->nullable()->index();
            $t->decimal('gross_salary', 18, 2)->nullable();
            $t->decimal('net_salary', 18, 2)->nullable();
            $t->unsignedBigInteger('branch_id')->nullable()->index();
            $t->string('status')->default('applicant'); // applicant, active, dormant, suspended, deceased, exit_in_progress, withdrawn, rejected
            $t->string('aml_risk')->default('low'); // low, medium, high
            $t->boolean('is_pep')->default(false);
            $t->string('source_of_funds')->nullable();
            $t->boolean('is_staff')->default(false);
            $t->boolean('is_board_member')->default(false);
            $t->boolean('iprs_verified')->default(false);
            $t->boolean('marketing_consent')->default(false);
            $t->date('application_date')->nullable();
            $t->date('joined_date')->nullable();
            $t->date('exit_date')->nullable();
            $t->decimal('monthly_contribution', 18, 2)->default(0);
            $t->decimal('registration_fee_paid', 18, 2)->default(0);
            $t->string('photo_path')->nullable();
            $t->string('signature_path')->nullable();
            $t->timestamp('phone_changed_at')->nullable();
            $t->string('guardian_name')->nullable(); // for junior members
            $t->unsignedBigInteger('recruited_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('member_nominees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->string('type')->default('nominee'); // nominee, next_of_kin, signatory
            $t->string('name');
            $t->string('relationship')->nullable();
            $t->string('id_number')->nullable();
            $t->string('phone')->nullable();
            $t->date('date_of_birth')->nullable();
            $t->decimal('percentage', 5, 2)->default(0);
            $t->string('guardian_name')->nullable();
            $t->timestamps();
        });

        Schema::create('member_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->string('document_type'); // national_id, kra_pin, photo, signature, payslip, other
            $t->string('file_path');
            $t->string('original_name')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->timestamps();
        });

        Schema::create('member_exits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained();
            $t->date('notice_date');
            $t->date('earliest_exit_date');
            $t->string('reason')->nullable();
            $t->string('exit_type')->default('withdrawal'); // withdrawal, deceased, expelled
            $t->string('status')->default('notice'); // notice, pending_approval, approved, settled, cancelled
            $t->json('computation')->nullable(); // deposits, loans offset, fee, net
            $t->decimal('net_refund', 18, 2)->default(0);
            $t->string('payout_channel')->nullable(); // bank, mpesa, fosa
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        // Products
        Schema::create('share_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->decimal('par_value', 18, 2)->default(100);
            $t->unsignedInteger('min_shares')->default(200);
            $t->decimal('max_holding_percent', 6, 2)->default(20);
            $t->decimal('min_monthly_purchase', 18, 2)->default(0);
            $t->unsignedSmallInteger('completion_months')->default(12);
            $t->boolean('allow_installments')->default(true);
            $t->boolean('required_for_loan')->default(true);
            $t->decimal('transfer_fee', 18, 2)->default(0);
            $t->string('dividend_basis')->default('weighted_monthly'); // weighted_monthly, closing_balance
            $t->unsignedBigInteger('gl_account_id'); // share capital equity
            $t->unsignedBigInteger('fee_income_gl_id')->nullable();
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('deposit_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->decimal('min_monthly_contribution', 18, 2)->default(0);
            $t->string('contribution_change_rule')->nullable(); // e.g. increase anytime; decrease once a year
            $t->boolean('track_arrears')->default(true);
            $t->decimal('arrears_penalty', 18, 2)->default(0);
            $t->decimal('loan_multiplier', 6, 2)->default(3);
            $t->unsignedSmallInteger('min_deposit_age_months')->default(6);
            $t->string('interest_method')->default('weighted_monthly');
            $t->boolean('allow_lump_sum')->default(true);
            $t->unsignedSmallInteger('lump_sum_qualify_months')->default(0);
            $t->json('exit_offset_order')->nullable(); // ["penalty","interest","principal"]
            $t->unsignedBigInteger('gl_account_id'); // deposit liability
            $t->unsignedBigInteger('interest_expense_gl_id')->nullable();
            $t->unsignedBigInteger('interest_payable_gl_id')->nullable();
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('savings_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->json('eligible_member_types')->nullable();
            $t->decimal('opening_balance', 18, 2)->default(0);
            $t->decimal('min_balance', 18, 2)->default(0);
            $t->json('interest_tiers')->nullable(); // [{min, max, rate}]
            $t->string('interest_method')->default('daily_balance'); // daily_balance, min_monthly_balance
            $t->string('interest_posting')->default('quarterly'); // monthly, quarterly, annually
            $t->json('withdrawal_limits')->nullable(); // {counter:{per_txn,daily}, mpesa:{...}, app:{...}}
            $t->boolean('withdrawals_locked')->default(false); // target/junior
            $t->unsignedSmallInteger('free_withdrawals')->nullable();
            $t->unsignedSmallInteger('notice_days')->default(0);
            $t->unsignedSmallInteger('dormancy_months')->default(12);
            $t->boolean('allow_overdraft')->default(false);
            $t->boolean('self_open')->default(true);
            $t->string('withdrawal_charge_counter')->nullable(); // charge code
            $t->string('withdrawal_charge_mpesa')->nullable();
            $t->string('withdrawal_charge_bank')->nullable();
            $t->string('ledger_fee_charge')->nullable();
            $t->string('closure_charge')->nullable();
            $t->unsignedBigInteger('gl_account_id');
            $t->unsignedBigInteger('interest_expense_gl_id')->nullable();
            $t->unsignedBigInteger('interest_payable_gl_id')->nullable();
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('fd_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->json('terms')->nullable(); // [3,6,9,12]
            $t->json('rate_matrix')->nullable(); // [{term, min, max, rate}]
            $t->decimal('min_amount', 18, 2)->default(50000);
            $t->string('interest_payment')->default('maturity'); // maturity, monthly, compound
            $t->string('default_maturity_instruction')->default('pay_fosa'); // rollover_principal, rollover_all, pay_fosa, pay_mpesa, pay_bank
            $t->boolean('allow_premature')->default(true);
            $t->string('premature_penalty')->default('savings_rate'); // savings_rate, fee
            $t->decimal('premature_rate', 8, 4)->default(2);
            $t->decimal('wht_rate', 6, 2)->default(15);
            $t->decimal('max_lien_percent', 6, 2)->default(90);
            $t->boolean('non_members_allowed')->default(false);
            $t->unsignedBigInteger('gl_account_id');
            $t->unsignedBigInteger('interest_expense_gl_id')->nullable();
            $t->unsignedBigInteger('interest_payable_gl_id')->nullable();
            $t->unsignedBigInteger('wht_payable_gl_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        // Member sub-ledger accounts (shares, deposits, FOSA savings)
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->string('account_no')->unique();
            $t->foreignId('member_id')->constrained();
            $t->string('product_type'); // share, deposit, savings
            $t->unsignedBigInteger('product_id');
            $t->string('name')->nullable();
            $t->decimal('balance', 18, 2)->default(0);
            $t->decimal('hold_amount', 18, 2)->default(0); // liens, holds, pending B2C
            $t->decimal('pledged_amount', 18, 2)->default(0); // deposits pledged as guarantees
            $t->decimal('accrued_interest', 18, 4)->default(0);
            $t->decimal('target_amount', 18, 2)->nullable();
            $t->date('target_date')->nullable();
            $t->string('status')->default('active'); // pending, active, dormant, frozen, closed
            $t->string('mandate')->nullable(); // any_one, any_two, all
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->date('opened_at')->nullable();
            $t->date('closed_at')->nullable();
            $t->timestamp('last_transaction_at')->nullable();
            $t->timestamps();
            $t->index(['member_id', 'product_type']);
        });

        Schema::create('account_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained();
            $t->unsignedBigInteger('journal_id')->nullable()->index();
            $t->date('transaction_date')->index();
            $t->string('transaction_type', 30)->nullable();
            $t->string('description');
            $t->decimal('debit', 18, 2)->default(0);
            $t->decimal('credit', 18, 2)->default(0);
            $t->decimal('balance_after', 18, 2)->default(0);
            $t->string('channel')->nullable();
            $t->string('reference')->nullable();
            $t->timestamps();
        });

        Schema::create('account_holds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained();
            $t->decimal('amount', 18, 2);
            $t->string('reason'); // court_order, loan_security, uncleared_cheque, fraud, b2c_pending, fd_lien
            $t->string('reference')->nullable();
            $t->string('status')->default('active'); // active, released
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });

        Schema::create('standing_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained();
            $t->foreignId('from_account_id')->constrained('accounts');
            $t->string('to_type'); // account, loan
            $t->unsignedBigInteger('to_id');
            $t->decimal('amount', 18, 2);
            $t->unsignedTinyInteger('day_of_month')->default(1);
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->date('last_run_date')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
        });

        Schema::create('share_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('from_member_id')->constrained('members');
            $t->foreignId('to_member_id')->constrained('members');
            $t->decimal('amount', 18, 2);
            $t->decimal('fee', 18, 2)->default(0);
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('contribution_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->constrained();
            $t->decimal('old_amount', 18, 2);
            $t->decimal('new_amount', 18, 2);
            $t->date('effective_date');
            $t->string('status')->default('pending');
            $t->string('channel')->default('branch');
            $t->timestamps();
        });

        Schema::create('fixed_deposits', function (Blueprint $t) {
            $t->id();
            $t->string('fd_no')->unique();
            $t->foreignId('member_id')->constrained();
            $t->foreignId('fd_product_id')->constrained();
            $t->decimal('principal', 18, 2);
            $t->unsignedSmallInteger('term_months');
            $t->decimal('rate', 8, 4);
            $t->boolean('rate_overridden')->default(false);
            $t->date('start_date');
            $t->date('maturity_date');
            $t->decimal('accrued_interest', 18, 4)->default(0);
            $t->decimal('interest_paid', 18, 2)->default(0);
            $t->decimal('wht_deducted', 18, 2)->default(0);
            $t->decimal('lien_amount', 18, 2)->default(0);
            $t->string('maturity_instruction')->default('pay_fosa');
            $t->string('status')->default('pending'); // pending, active, matured, broken, closed
            $t->unsignedBigInteger('funding_account_id')->nullable();
            $t->unsignedBigInteger('rollover_of_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['fixed_deposits', 'contribution_changes', 'share_transfers', 'standing_orders', 'account_holds', 'account_transactions', 'accounts', 'fd_products', 'savings_products', 'deposit_products', 'share_products', 'member_exits', 'member_documents', 'member_nominees', 'members', 'member_categories', 'employers'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
