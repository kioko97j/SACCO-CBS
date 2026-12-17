<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 2: General Ledger; Module 16: Fees, Charges & Taxes; Module 17: Notifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gl_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('type'); // asset, liability, equity, income, expense
            $t->string('category')->nullable(); // cash, loans, provisions, investments, ppe, clearing, deposits, other_liabilities, capital, income, expense
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->boolean('is_header')->default(false);
            $t->boolean('is_control')->default(false); // posted only by the system
            $t->boolean('allow_manual')->default(true);
            $t->string('normal_balance', 6)->default('debit'); // debit | credit
            $t->string('sasra_line')->nullable(); // SASRA return line mapping
            $t->boolean('is_liquid_asset')->default(false); // for liquidity ratio
            $t->boolean('is_core_capital')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('transaction_types', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique(); // DEP-MPESA, WDL-CASH, LN-DISB, LN-REPAY ...
            $t->string('name');
            $t->string('statement_description')->nullable();
            $t->unsignedBigInteger('debit_gl_id')->nullable();
            $t->unsignedBigInteger('credit_gl_id')->nullable();
            $t->string('module')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('journals', function (Blueprint $t) {
            $t->id();
            $t->string('journal_no')->unique();
            $t->date('transaction_date')->index();
            $t->date('value_date')->nullable();
            $t->string('narration');
            $t->string('source')->default('manual'); // manual, mpesa, teller, loan, checkoff, eod, bank, dividend, system
            $t->string('transaction_type')->nullable()->index();
            $t->string('reference')->nullable()->index(); // e.g. M-Pesa receipt
            $t->string('channel')->nullable(); // mpesa, bank, cash, checkoff, internal, app, ussd
            $t->string('status')->default('posted'); // pending, posted, reversed, rejected
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('reversal_of_id')->nullable();
            $t->unsignedBigInteger('reversed_by_id')->nullable();
            $t->unsignedBigInteger('maker_id')->nullable();
            $t->unsignedBigInteger('checker_id')->nullable();
            $t->json('attachments')->nullable();
            $t->decimal('total', 18, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('gl_account_id')->constrained();
            $t->decimal('debit', 18, 2)->default(0);
            $t->decimal('credit', 18, 2)->default(0);
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->unsignedBigInteger('account_id')->nullable()->index(); // member account (share/deposit/savings)
            $t->unsignedBigInteger('loan_id')->nullable()->index();
            $t->unsignedBigInteger('cost_centre_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('narration')->nullable();
            $t->index(['gl_account_id', 'journal_id']);
        });

        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->foreignId('gl_account_id')->constrained();
            $t->unsignedBigInteger('cost_centre_id')->nullable();
            $t->json('monthly_amounts')->nullable(); // 12 values
            $t->decimal('annual_amount', 18, 2)->default(0);
            $t->string('status')->default('draft'); // draft, approved
            $t->timestamps();
        });

        Schema::create('journal_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('narration');
            $t->json('lines'); // [{gl_account_id, debit, credit}]
            $t->string('frequency')->default('monthly'); // monthly, manual
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('payment_vouchers', function (Blueprint $t) {
            $t->id();
            $t->string('voucher_no')->unique();
            $t->date('voucher_date');
            $t->string('payee');
            $t->string('payee_pin')->nullable();
            $t->unsignedBigInteger('expense_gl_id');
            $t->unsignedBigInteger('payment_gl_id'); // bank / mpesa
            $t->decimal('amount', 18, 2);
            $t->decimal('wht_rate', 6, 2)->default(0);
            $t->decimal('wht_amount', 18, 2)->default(0);
            $t->decimal('net_amount', 18, 2);
            $t->string('description');
            $t->string('status')->default('pending'); // pending, approved, paid, rejected
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('maker_id')->nullable();
            $t->timestamps();
        });

        // Module 16: Charges engine
        Schema::create('charges', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->string('calculation')->default('fixed'); // fixed, percentage, tiered
            $t->decimal('amount', 18, 2)->default(0);
            $t->decimal('percentage', 8, 4)->default(0);
            $t->json('tiers')->nullable(); // [{min, max, amount, percentage}]
            $t->decimal('min_amount', 18, 2)->nullable();
            $t->decimal('max_amount', 18, 2)->nullable();
            $t->string('trigger')->default('event'); // event, periodic
            $t->string('event')->nullable(); // withdrawal_mpesa, withdrawal_counter, loan_disbursement, account_opening, monthly_ledger, statement, share_transfer, registration
            $t->boolean('excise_applicable')->default(false);
            $t->foreignId('income_gl_id')->constrained('gl_accounts');
            $t->decimal('waiver_limit', 18, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('charge_waivers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('charge_id')->constrained();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->string('reference')->nullable();
            $t->decimal('amount', 18, 2);
            $t->string('reason');
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamps();
        });

        // Module 17: Notifications
        Schema::create('sms_templates', function (Blueprint $t) {
            $t->id();
            $t->string('event', 60);
            $t->string('language', 5)->default('en');
            $t->text('body');
            $t->string('channel')->default('sms'); // sms, email
            $t->boolean('is_transactional')->default(true);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event', 'language', 'channel']);
        });

        Schema::create('notifications_log', function (Blueprint $t) {
            $t->id();
            $t->string('channel')->default('sms');
            $t->string('event')->nullable()->index();
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->string('recipient');
            $t->text('message');
            $t->string('status')->default('queued'); // queued, sent, delivered, failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->text('provider_response')->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->decimal('cost', 10, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('sms_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('message');
            $t->json('segment')->nullable(); // {branch_id, category, status}
            $t->timestamp('scheduled_at')->nullable();
            $t->string('status')->default('draft'); // draft, pending_approval, approved, sent
            $t->unsignedInteger('recipients')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['sms_campaigns', 'notifications_log', 'sms_templates', 'charge_waivers', 'charges', 'payment_vouchers', 'journal_templates', 'budgets', 'journal_lines', 'journals', 'transaction_types', 'gl_accounts'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
