<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 11 M-Pesa, 12 Bank, 13 Teller, 14 Digital channels, 15 Dividends, 18 Fixed assets.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Module 11: M-Pesa ----
        Schema::create('mpesa_shortcodes', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type')->default('paybill'); // paybill, b2c, till
            $t->string('shortcode', 20)->unique();
            $t->string('environment')->default('sandbox');
            $t->text('secrets')->nullable(); // encrypted: consumer_key, consumer_secret, passkey, initiator_name, initiator_password, security_credential
            $t->boolean('validation_enabled')->default(false);
            $t->string('validation_timeout_action')->default('Completed'); // Completed | Cancelled
            $t->boolean('reject_unresolved')->default(false);
            $t->decimal('min_amount', 18, 2)->default(10);
            $t->decimal('max_amount', 18, 2)->default(250000);
            $t->unsignedBigInteger('collection_gl_id')->nullable(); // Paybill collection / B2C utility
            $t->unsignedBigInteger('charges_gl_id')->nullable();
            $t->unsignedBigInteger('suspense_gl_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->decimal('last_balance', 18, 2)->nullable();
            $t->timestamp('balance_checked_at')->nullable();
            $t->timestamp('urls_registered_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('mpesa_reference_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique(); // DEP, SHR, SAV, LN, REG, HOL
            $t->string('target_type'); // deposit, share, savings, loan, registration, product
            $t->unsignedBigInteger('product_id')->nullable(); // specific savings/deposit product
            $t->string('description')->nullable();
            $t->boolean('accept_mpesa')->default(true);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('mpesa_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('trans_id')->unique(); // M-Pesa receipt
            $t->string('transaction_type')->nullable(); // Pay Bill, CustomerPayBillOnline
            $t->string('source')->default('c2b'); // c2b, stk, statement, simulated
            $t->dateTime('trans_time')->nullable();
            $t->decimal('amount', 18, 2);
            $t->string('shortcode', 20)->nullable();
            $t->string('bill_ref')->nullable();
            $t->string('msisdn')->nullable();
            $t->string('payer_name')->nullable();
            $t->decimal('org_balance', 18, 2)->nullable();
            $t->json('raw')->nullable();
            $t->string('status')->default('received'); // received, posted, suspense, allocated, reversed, refunded
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->string('resolved_target')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('stk_request_id')->nullable();
            $t->unsignedBigInteger('allocated_by')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::create('mpesa_stk_requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_ref')->unique();
            $t->string('merchant_request_id')->nullable();
            $t->string('checkout_request_id')->nullable()->index();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->string('target_type'); // share, deposit, savings, loan, registration, fd
            $t->unsignedBigInteger('target_id')->nullable();
            $t->decimal('amount', 18, 2);
            $t->string('phone');
            $t->string('channel')->default('app'); // app, ussd, portal, staff
            $t->string('status')->default('pending'); // pending, success, failed, cancelled, timeout
            $t->string('result_code')->nullable();
            $t->string('result_desc')->nullable();
            $t->string('mpesa_receipt')->nullable();
            $t->unsignedBigInteger('initiated_by')->nullable();
            $t->unsignedTinyInteger('query_attempts')->default(0);
            $t->timestamps();
        });

        Schema::create('mpesa_b2c_requests', function (Blueprint $t) {
            $t->id();
            $t->string('internal_ref')->unique();
            $t->string('originator_type'); // withdrawal, loan_disbursement, dividend, refund, exit
            $t->unsignedBigInteger('originator_id')->nullable();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->unsignedBigInteger('account_id')->nullable(); // source account (hold placed)
            $t->unsignedBigInteger('hold_id')->nullable();
            $t->string('phone');
            $t->decimal('amount', 18, 2);
            $t->decimal('charge', 18, 2)->default(0);
            $t->string('command_id')->default('BusinessPayment');
            $t->string('status')->default('queued'); // queued, sent, success, failed, pending_confirmation, awaiting_approval
            $t->string('conversation_id')->nullable()->index();
            $t->string('originator_conversation_id')->nullable()->index();
            $t->string('mpesa_receipt')->nullable();
            $t->string('result_code')->nullable();
            $t->string('result_desc')->nullable();
            $t->json('result_raw')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('initiated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('mpesa_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->string('shortcode', 20);
            $t->date('statement_date');
            $t->string('receipt_no')->index();
            $t->dateTime('completion_time')->nullable();
            $t->string('details')->nullable();
            $t->decimal('paid_in', 18, 2)->default(0);
            $t->decimal('withdrawn', 18, 2)->default(0);
            $t->decimal('balance', 18, 2)->nullable();
            $t->string('match_status')->default('unmatched'); // matched, missing_in_system, amount_mismatch, created
            $t->unsignedBigInteger('mpesa_transaction_id')->nullable();
            $t->timestamps();
        });

        // ---- Module 12: Bank ----
        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('bank_name');
            $t->string('branch_name')->nullable();
            $t->string('account_no')->unique();
            $t->string('account_name')->nullable();
            $t->string('currency', 3)->default('KES');
            $t->string('purpose')->default('collections'); // collections, operations, investments
            $t->unsignedBigInteger('gl_account_id');
            $t->unsignedBigInteger('charges_gl_id')->nullable();
            $t->json('api_config')->nullable();
            $t->text('secrets')->nullable();
            $t->string('statement_format')->default('csv'); // csv, mt940
            $t->json('column_mapping')->nullable();
            $t->unsignedSmallInteger('match_date_window')->default(3);
            $t->decimal('match_tolerance', 18, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('bank_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_account_id')->constrained();
            $t->date('transaction_date');
            $t->string('reference')->nullable();
            $t->string('narration')->nullable();
            $t->decimal('debit', 18, 2)->default(0); // money out
            $t->decimal('credit', 18, 2)->default(0); // money in
            $t->decimal('balance', 18, 2)->nullable();
            $t->string('source')->default('import'); // import, api
            $t->string('status')->default('unmatched'); // unmatched, matched, allocated, suspense, ignored
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->string('resolved_target')->nullable();
            $t->timestamps();
        });

        Schema::create('bank_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_account_id')->constrained();
            $t->date('statement_date');
            $t->decimal('statement_balance', 18, 2);
            $t->decimal('gl_balance', 18, 2);
            $t->json('items')->nullable(); // unpresented, uncredited, bank only
            $t->decimal('difference', 18, 2)->default(0);
            $t->string('status')->default('draft'); // draft, approved
            $t->unsignedBigInteger('prepared_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
        });

        Schema::create('outbound_payments', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->foreignId('bank_account_id')->constrained();
            $t->string('payment_type')->default('EFT'); // EFT, RTGS, PesaLink
            $t->string('beneficiary_name');
            $t->string('beneficiary_bank')->nullable();
            $t->string('beneficiary_account');
            $t->decimal('amount', 18, 2);
            $t->string('purpose')->nullable(); // loan_disbursement, refund, supplier
            $t->string('originator_type')->nullable();
            $t->unsignedBigInteger('originator_id')->nullable();
            $t->string('status')->default('pending'); // pending, approved, batched, paid, failed
            $t->string('batch_no')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
        });

        // ---- Module 13: Teller ----
        Schema::create('vaults', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained();
            $t->string('name');
            $t->unsignedBigInteger('gl_account_id');
            $t->json('custodians')->nullable(); // user ids (dual control)
            $t->decimal('balance', 18, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('tills', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->foreignId('branch_id')->constrained();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('gl_account_id');
            $t->decimal('max_cash', 18, 2)->default(500000);
            $t->decimal('balance', 18, 2)->default(0);
            $t->string('status')->default('closed'); // open, closed, locked
            $t->date('business_date')->nullable();
            $t->timestamps();
        });

        Schema::create('till_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('till_id')->constrained();
            $t->unsignedBigInteger('user_id');
            $t->date('business_date');
            $t->decimal('opening_balance', 18, 2)->default(0);
            $t->json('opening_denominations')->nullable();
            $t->decimal('expected_closing', 18, 2)->nullable();
            $t->decimal('counted_closing', 18, 2)->nullable();
            $t->json('closing_denominations')->nullable();
            $t->decimal('difference', 18, 2)->default(0);
            $t->string('status')->default('open'); // open, closing, closed
            $t->unsignedBigInteger('supervisor_id')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
        });

        Schema::create('cash_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('from_type'); // vault, till, bank
            $t->unsignedBigInteger('from_id');
            $t->string('to_type');
            $t->unsignedBigInteger('to_id');
            $t->decimal('amount', 18, 2);
            $t->json('denominations')->nullable();
            $t->string('status')->default('pending'); // pending, confirmed, rejected
            $t->unsignedBigInteger('initiated_by');
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
        });

        Schema::create('teller_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('receipt_no')->unique();
            $t->foreignId('till_id')->constrained();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('member_id')->nullable();
            $t->string('type'); // deposit, withdrawal, loan_repayment, fee, share_purchase
            $t->string('target_type')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->decimal('amount', 18, 2);
            $t->decimal('charge', 18, 2)->default(0);
            $t->json('denominations')->nullable();
            $t->string('depositor_name')->nullable();
            $t->string('depositor_id_no')->nullable();
            $t->string('source_of_funds')->nullable();
            $t->boolean('large_cash_flag')->default(false);
            $t->string('status')->default('posted'); // posted, pending_approval, reversed
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->date('business_date');
            $t->timestamps();
        });

        // ---- Module 14: Digital channels ----
        Schema::create('channel_users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->unique()->constrained();
            $t->string('phone');
            $t->string('pin_hash')->nullable();
            $t->string('password')->nullable(); // portal
            $t->string('device_id')->nullable();
            $t->string('status')->default('pending'); // pending, active, locked, deactivated
            $t->unsignedTinyInteger('failed_attempts')->default(0);
            $t->string('otp_code')->nullable();
            $t->timestamp('otp_expires_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_channel')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('channel_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->string('channel'); // app, ussd, portal
            $t->string('session_id')->nullable();
            $t->string('phone')->nullable();
            $t->string('action');
            $t->string('status')->default('ok');
            $t->json('data')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamps();
        });

        // ---- Module 15: Dividends ----
        Schema::create('dividend_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->string('type')->default('simulation'); // simulation, final
            $t->string('basis')->default('weighted_monthly');
            $t->decimal('share_rate', 8, 4);
            $t->decimal('deposit_rate', 8, 4);
            $t->decimal('dividend_wht_rate', 6, 2)->default(5);
            $t->decimal('interest_wht_rate', 6, 2)->default(15);
            $t->string('resolution_ref')->nullable();
            $t->string('status')->default('computed'); // computed, pending_approval, approved, posted, paid
            $t->decimal('total_dividend', 18, 2)->default(0);
            $t->decimal('total_interest', 18, 2)->default(0);
            $t->decimal('total_wht', 18, 2)->default(0);
            $t->decimal('total_deductions', 18, 2)->default(0);
            $t->decimal('total_net', 18, 2)->default(0);
            $t->unsignedInteger('member_count')->default(0);
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('dividend_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dividend_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained();
            $t->decimal('share_balance', 18, 2)->default(0);
            $t->decimal('deposit_balance', 18, 2)->default(0);
            $t->decimal('gross_dividend', 18, 2)->default(0);
            $t->decimal('gross_interest', 18, 2)->default(0);
            $t->decimal('wht_dividend', 18, 2)->default(0);
            $t->decimal('wht_interest', 18, 2)->default(0);
            $t->decimal('deductions', 18, 2)->default(0);
            $t->json('deduction_details')->nullable();
            $t->decimal('net_amount', 18, 2)->default(0);
            $t->string('payout_option')->default('fosa'); // fosa, mpesa, bank, capitalise_deposits, capitalise_shares
            $t->string('payout_status')->default('pending'); // pending, paid, failed
            $t->string('payout_reference')->nullable();
            $t->timestamps();
        });

        // ---- Module 18: Fixed Assets ----
        Schema::create('asset_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('depreciation_method')->default('straight_line'); // straight_line, reducing_balance
            $t->decimal('rate', 6, 2)->default(0); // % p.a.
            $t->unsignedSmallInteger('useful_life_years')->nullable();
            $t->decimal('capitalisation_threshold', 18, 2)->default(10000);
            $t->unsignedBigInteger('cost_gl_id');
            $t->unsignedBigInteger('accum_depreciation_gl_id');
            $t->unsignedBigInteger('depreciation_expense_gl_id');
            $t->unsignedBigInteger('disposal_gl_id')->nullable();
            $t->boolean('is_land')->default(false);
            $t->timestamps();
        });

        Schema::create('fixed_assets', function (Blueprint $t) {
            $t->id();
            $t->string('tag_no')->unique();
            $t->string('name');
            $t->foreignId('asset_category_id')->constrained();
            $t->date('acquisition_date');
            $t->decimal('cost', 18, 2);
            $t->decimal('residual_value', 18, 2)->default(0);
            $t->decimal('accumulated_depreciation', 18, 2)->default(0);
            $t->decimal('revaluation_amount', 18, 2)->default(0);
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('location')->nullable();
            $t->unsignedBigInteger('custodian_id')->nullable();
            $t->string('serial_no')->nullable();
            $t->string('supplier')->nullable();
            $t->string('status')->default('active'); // active, disposed, written_off
            $t->date('disposal_date')->nullable();
            $t->decimal('disposal_amount', 18, 2)->nullable();
            $t->date('last_depreciation_date')->nullable();
            $t->date('last_verified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('asset_depreciation', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fixed_asset_id')->constrained();
            $t->date('period_date');
            $t->decimal('amount', 18, 2);
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['asset_depreciation', 'fixed_assets', 'asset_categories', 'dividend_lines', 'dividend_runs', 'channel_sessions', 'channel_users', 'teller_transactions', 'cash_transfers', 'till_sessions', 'tills', 'vaults', 'outbound_payments', 'bank_reconciliations', 'bank_statement_lines', 'bank_accounts', 'mpesa_statement_lines', 'mpesa_b2c_requests', 'mpesa_stk_requests', 'mpesa_transactions', 'mpesa_reference_codes', 'mpesa_shortcodes'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
