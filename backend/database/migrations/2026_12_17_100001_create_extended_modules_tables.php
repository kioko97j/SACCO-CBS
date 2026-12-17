<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modules 20-24: Human Resources & Payroll, Registry & File Tracking, Micro-credit Groups,
 * Stores & Procurement, Cheques & Clearing. Plus insurers and withdrawal notices.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ------------------------------------------------------------ Human Resources
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->boolean('is_registry')->default(false); // registry department dispatches / recalls member files
            $t->unsignedBigInteger('cost_centre_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::table('users', function (Blueprint $t) {
            $t->unsignedBigInteger('department_id')->nullable()->after('branch_id')->index();
        });

        Schema::create('designations', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->decimal('transaction_limit', 18, 2)->nullable(); // most a holder may transact without authorisation
            $t->string('remarks')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('employee_no', 30)->unique();
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('first_name');
            $t->string('last_name');
            $t->string('other_names')->nullable();
            $t->string('id_number', 30)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('gender', 10)->nullable();
            $t->date('date_of_birth')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('designation_id')->nullable();
            $t->string('employment_type', 20)->default('permanent'); // permanent, contract, casual, intern
            $t->date('employment_date')->nullable();
            $t->date('contract_end_date')->nullable();
            $t->date('termination_date')->nullable();
            $t->string('blood_group', 5)->nullable();
            $t->string('kra_pin', 20)->nullable();
            $t->string('nssf_no', 30)->nullable();
            $t->string('shif_no', 30)->nullable();
            $t->string('pay_mode', 20)->default('savings'); // savings (FOSA account), bank
            $t->unsignedBigInteger('savings_account_id')->nullable();
            $t->string('bank_name')->nullable();
            $t->string('bank_account_no')->nullable();
            $t->boolean('online_notifications')->default(false);
            $t->string('status', 20)->default('active'); // active, suspended, terminated
            $t->boolean('is_locked')->default(false);
            $t->string('remarks')->nullable();
            $t->timestamps();
        });

        Schema::create('employee_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('description')->nullable();
            $t->string('path');
            $t->string('original_name')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->timestamps();
        });

        Schema::create('salary_heads', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('type', 12); // earning, deduction
            // basic, allowance, benefit | paye, nssf, shif, housing_levy, pension | member_deposit, share_capital, loan_repayment, other
            $t->string('category', 20)->default('allowance');
            $t->boolean('is_taxable')->default(true);
            $t->unsignedBigInteger('gl_account_id')->nullable(); // expense GL (earnings) / payable GL (deductions)
            $t->unsignedSmallInteger('sort')->default(50);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('salary_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('remarks')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('salary_group_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salary_group_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('salary_head_id');
            $t->string('value_type', 20)->default('fixed'); // fixed, percent_of_basic
            $t->decimal('value', 18, 2)->default(0);
            $t->string('rounding', 20)->default('none'); // none, away_from_zero, to_even
            $t->timestamps();
        });

        Schema::create('salary_cards', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->unique();
            $t->unsignedBigInteger('salary_group_id');
            $t->decimal('basic_pay', 18, 2)->nullable(); // overrides the group's basic salary
            $t->boolean('tax_exempt')->default(false);
            $t->decimal('exempt_amount', 18, 2)->default(0);
            $t->boolean('is_locked')->default(false);
            $t->string('remarks')->nullable();
            $t->timestamps();
        });

        Schema::create('salary_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->decimal('tax_relief', 18, 2)->default(2400);
            $t->decimal('max_pension_relief', 18, 2)->default(30000);
            $t->string('status', 20)->default('open'); // open, processed, closing, closed
            $t->json('filters')->nullable(); // salary groups / branches / departments processed
            $t->timestamp('processed_at')->nullable();
            $t->unsignedBigInteger('processed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->string('remarks')->nullable();
            $t->timestamps();
            $t->unique(['year', 'month']);
        });

        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salary_period_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id')->index();
            $t->unsignedBigInteger('salary_card_id');
            $t->unsignedBigInteger('salary_group_id');
            $t->decimal('basic', 18, 2)->default(0);
            $t->decimal('gross', 18, 2)->default(0);
            $t->decimal('taxable', 18, 2)->default(0);
            $t->decimal('paye', 18, 2)->default(0);
            $t->decimal('total_deductions', 18, 2)->default(0);
            $t->decimal('net', 18, 2)->default(0);
            $t->decimal('employer_cost', 18, 2)->default(0);
            $t->string('status', 20)->default('processed'); // processed, warning, paid
            $t->string('warning')->nullable();
            $t->timestamps();
            $t->unique(['salary_period_id', 'employee_id']);
        });

        Schema::create('payslip_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payslip_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('salary_head_id')->nullable();
            $t->string('name');
            $t->string('type', 12); // earning, deduction, employer
            $t->string('category', 20)->nullable();
            $t->decimal('amount', 18, 2);
            $t->unsignedBigInteger('gl_account_id')->nullable();
        });

        // ------------------------------------------------------------ Registry & file tracking
        Schema::create('zones', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->unsignedBigInteger('employer_id')->nullable();
            $t->string('division')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('stations', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->unsignedBigInteger('zone_id');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::table('members', function (Blueprint $t) {
            $t->unsignedBigInteger('station_id')->nullable()->index();
        });

        Schema::create('delegates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('member_id');
            $t->unsignedBigInteger('zone_id')->nullable();
            $t->string('role', 20)->default('delegate'); // delegate, director, supervisory, committee
            $t->date('elected_on')->nullable();
            $t->date('term_ends')->nullable();
            $t->boolean('is_locked')->default(false);
            $t->string('remarks')->nullable();
            $t->timestamps();
        });

        Schema::create('member_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('member_id')->unique();
            $t->string('file_no', 30)->unique();
            $t->unsignedBigInteger('department_id')->nullable(); // where the file is now
            $t->string('status', 20)->default('in_registry'); // in_registry, in_transit, out
            $t->timestamps();
        });

        Schema::create('file_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_file_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('from_department_id')->nullable();
            $t->unsignedBigInteger('to_department_id');
            $t->string('carrier')->nullable();
            $t->string('remarks')->nullable();
            $t->string('type', 12)->default('dispatch'); // dispatch, recall
            $t->string('status', 20)->default('in_transit'); // in_transit, received
            $t->unsignedBigInteger('dispatched_by');
            $t->timestamp('dispatched_at');
            $t->unsignedBigInteger('received_by')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
        });

        // ------------------------------------------------------------ Micro-credit groups
        Schema::create('credit_officers', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('phone', 20)->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('member_groups', function (Blueprint $t) {
            $t->id();
            $t->string('group_no', 30)->unique();
            $t->string('name');
            $t->unsignedBigInteger('credit_officer_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->date('registration_date')->nullable();
            $t->string('meeting_day', 12)->nullable();
            $t->string('meeting_frequency', 12)->default('weekly'); // weekly, fortnightly, monthly
            $t->string('meeting_place')->nullable();
            $t->string('status', 20)->default('active'); // active, dormant, closed
            $t->string('remarks')->nullable();
            $t->timestamps();
        });

        Schema::create('member_group_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_group_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('member_id');
            $t->string('role', 20)->default('member'); // chairperson, secretary, treasurer, member
            $t->date('joined_on')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['member_group_id', 'member_id']);
        });

        Schema::create('group_apportionments', function (Blueprint $t) {
            $t->id();
            $t->string('apportionment_no', 30)->unique();
            $t->unsignedBigInteger('member_group_id');
            $t->decimal('amount', 18, 2);
            $t->unsignedBigInteger('debit_gl_id'); // where the money came in (bank, cash, M-Pesa)
            $t->string('reference')->nullable();
            $t->date('business_date');
            $t->json('lines'); // [{member_id, target, target_id, amount}]
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('posted_by');
            $t->timestamps();
        });

        // ------------------------------------------------------------ Stores & procurement
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('contact_person')->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->string('kra_pin', 20)->nullable();
            $t->unsignedBigInteger('gl_account_id')->nullable(); // payable GL
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('inventory_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->unsignedBigInteger('stock_gl_id')->nullable();
            $t->unsignedBigInteger('expense_gl_id')->nullable();
            $t->string('remarks')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('package_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('remarks')->nullable();
            $t->timestamps();
        });

        Schema::create('units_of_measure', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->decimal('contains', 12, 3)->default(1);
            $t->unsignedBigInteger('base_unit_id')->nullable();
            $t->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->unsignedBigInteger('inventory_category_id');
            $t->unsignedBigInteger('package_type_id')->nullable();
            $t->unsignedBigInteger('unit_id')->nullable();
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->unsignedBigInteger('stock_gl_id')->nullable();
            $t->unsignedBigInteger('expense_gl_id')->nullable();
            $t->decimal('reorder_point', 12, 2)->default(0);
            $t->decimal('max_order', 12, 2)->nullable();
            $t->decimal('economic_order', 12, 2)->nullable();
            $t->unsignedInteger('units_per_pack')->nullable();
            $t->unsignedInteger('lead_days')->nullable();
            $t->decimal('quantity_on_hand', 14, 2)->default(0);
            $t->decimal('average_cost', 18, 4)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->string('movement_no', 30)->unique();
            $t->unsignedBigInteger('inventory_item_id')->index();
            $t->string('type', 12); // receipt, issue, adjustment
            $t->decimal('quantity', 14, 2); // signed: + in, - out
            $t->decimal('unit_cost', 18, 4)->default(0);
            $t->decimal('total', 18, 2)->default(0);
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('cost_centre_id')->nullable();
            $t->string('payment', 12)->nullable(); // credit (supplier payable), paid (GL)
            $t->unsignedBigInteger('payment_gl_id')->nullable();
            $t->string('reference')->nullable();
            $t->string('remarks')->nullable();
            $t->decimal('balance_after', 14, 2)->default(0);
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->date('business_date');
            $t->timestamps();
        });

        // ------------------------------------------------------------ Cheques & clearing
        Schema::create('cheque_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->unsignedSmallInteger('maturity_days')->default(3);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('unpay_reasons', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->string('charge_code', 30)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('insurers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('email')->nullable();
            $t->string('phone', 20)->nullable();
            $t->unsignedBigInteger('gl_account_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('external_cheques', function (Blueprint $t) {
            $t->id();
            $t->string('cheque_no', 30);
            $t->unsignedBigInteger('cheque_type_id');
            $t->string('drawer');
            $t->string('drawer_bank');
            $t->string('drawer_branch')->nullable();
            $t->decimal('amount', 18, 2);
            $t->unsignedBigInteger('account_id');
            $t->unsignedBigInteger('member_id');
            $t->date('received_date');
            $t->date('maturity_date');
            $t->string('status', 20)->default('received'); // received, banked, cleared, unpaid
            $t->unsignedBigInteger('hold_id')->nullable();
            $t->unsignedBigInteger('bank_account_id')->nullable();
            $t->timestamp('banked_at')->nullable();
            $t->unsignedBigInteger('banked_by')->nullable();
            $t->timestamp('cleared_at')->nullable();
            $t->unsignedBigInteger('cleared_by')->nullable();
            $t->unsignedBigInteger('unpay_reason_id')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('clear_journal_id')->nullable();
            $t->unsignedBigInteger('received_by');
            $t->string('reference')->nullable();
            $t->timestamps();
        });

        Schema::create('inhouse_cheques', function (Blueprint $t) {
            $t->id();
            $t->string('voucher_no', 30)->unique();
            $t->string('source', 10); // gl, account
            $t->unsignedBigInteger('gl_account_id')->nullable();
            $t->unsignedBigInteger('account_id')->nullable();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->unsignedBigInteger('cost_centre_id')->nullable();
            $t->decimal('amount', 18, 2);
            $t->decimal('charge', 18, 2)->default(0);
            $t->string('payee');
            $t->string('reference')->nullable();
            $t->string('status', 20)->default('written'); // written, printed, paid, cancelled
            $t->string('cheque_no', 30)->nullable();
            $t->unsignedBigInteger('bank_account_id')->nullable();
            $t->unsignedBigInteger('written_by');
            $t->unsignedBigInteger('printed_by')->nullable();
            $t->timestamp('printed_at')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('paid_journal_id')->nullable();
            $t->timestamps();
        });

        Schema::create('cheque_books', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('account_id');
            $t->unsignedBigInteger('member_id');
            $t->unsignedSmallInteger('leaves');
            $t->unsignedBigInteger('first_no');
            $t->unsignedBigInteger('last_no');
            $t->date('issued_on');
            $t->string('status', 20)->default('issued'); // issued, cancelled
            $t->string('remarks')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });

        // ------------------------------------------------------------ Treasury
        Schema::table('cash_transfers', function (Blueprint $t) {
            $t->string('reference', 100)->nullable()->after('denominations');
        });

        Schema::create('withdrawal_notices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('account_id');
            $t->unsignedBigInteger('member_id');
            $t->decimal('amount', 18, 2);
            $t->date('notice_date');
            $t->date('available_on');
            $t->string('remarks')->nullable();
            $t->string('status', 20)->default('pending'); // pending, authorized, rejected, paid
            $t->unsignedBigInteger('authorized_by')->nullable();
            $t->timestamp('authorized_at')->nullable();
            $t->string('authorization_remarks')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['withdrawal_notices', 'cheque_books', 'inhouse_cheques', 'external_cheques', 'insurers', 'unpay_reasons', 'cheque_types', 'stock_movements', 'inventory_items',
            'units_of_measure', 'package_types', 'inventory_categories', 'suppliers', 'group_apportionments', 'member_group_members', 'member_groups', 'credit_officers',
            'file_movements', 'member_files', 'delegates', 'stations', 'zones', 'payslip_lines', 'payslips', 'salary_periods', 'salary_cards', 'salary_group_lines',
            'salary_groups', 'salary_heads', 'employee_documents', 'employees', 'designations', 'departments'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
        Schema::table('cash_transfers', fn (Blueprint $t) => $t->dropColumn('reference'));
        Schema::table('members', fn (Blueprint $t) => $t->dropColumn('station_id'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('department_id'));
    }
};
