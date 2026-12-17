<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 1: System Administration and Security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('group')->index();
            $t->string('key')->unique();
            $t->text('value')->nullable();
            $t->string('type')->default('string'); // string, number, boolean, json, date, gl
            $t->string('label')->nullable();
            $t->string('description')->nullable();
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->string('name');
            $t->string('county')->nullable();
            $t->string('type')->default('branch'); // branch, agency, sales_point
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->unsignedBigInteger('cash_gl_id')->nullable();
            $t->string('mpesa_till')->nullable();
            $t->string('phone')->nullable();
            $t->string('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('cost_centres', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('type')->default('department'); // branch, department, product_line
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('financial_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('status')->default('open'); // open, closed
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->unique(['year', 'month']);
        });

        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('name');
            $t->boolean('recurring')->default(false);
            $t->timestamps();
        });

        Schema::create('lookups', function (Blueprint $t) {
            $t->id();
            $t->string('type')->index(); // occupation, relationship, id_type, county, bank, loan_purpose, rejection_reason, exit_reason, member_category
            $t->string('code', 40);
            $t->string('name');
            $t->json('meta')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['type', 'code']);
        });

        Schema::create('number_sequences', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique(); // member, account, loan, receipt, journal, fd, voucher
            $t->string('prefix')->default('');
            $t->unsignedTinyInteger('padding')->default(6);
            $t->unsignedBigInteger('next_number')->default(1);
            $t->boolean('include_branch')->default(false);
            $t->timestamps();
        });

        // Roles & permissions: Module x Screen x Action matrix
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique(); // e.g. loans.products.create
            $t->string('module');
            $t->string('section'); // setup | operations
            $t->string('screen');
            $t->string('action'); // view, create, edit, approve, reverse, export, delete
            $t->string('description')->nullable();
            $t->timestamps();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('role_user', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'user_id']);
        });

        Schema::create('role_limits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->string('transaction_type'); // e.g. cash_withdrawal, cash_deposit, journal, loan_approval
            $t->decimal('per_transaction_limit', 18, 2)->default(0);
            $t->decimal('daily_limit', 18, 2)->default(0);
            $t->timestamps();
            $t->unique(['role_id', 'transaction_type']);
        });

        Schema::create('sod_rules', function (Blueprint $t) {
            $t->id();
            $t->string('permission_a');
            $t->string('permission_b');
            $t->string('description')->nullable();
            $t->timestamps();
        });

        // Approval workflows (maker-checker)
        Schema::create('approval_workflows', function (Blueprint $t) {
            $t->id();
            $t->string('type')->unique(); // loan_approval, journal, reversal, member_exit, mpesa_b2c, setup_change, user_create ...
            $t->string('name');
            $t->unsignedInteger('sla_hours')->default(24);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('approval_workflow_levels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('approval_workflow_id')->constrained()->cascadeOnDelete();
            $t->decimal('min_amount', 18, 2)->default(0);
            $t->decimal('max_amount', 18, 2)->nullable();
            $t->boolean('insider_only')->default(false);
            $t->unsignedTinyInteger('level');
            $t->foreignId('role_id')->constrained();
            $t->timestamps();
        });

        Schema::create('approval_requests', function (Blueprint $t) {
            $t->id();
            $t->string('type')->index();
            $t->string('title');
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('payload')->nullable();
            $t->decimal('amount', 18, 2)->default(0);
            $t->boolean('is_insider')->default(false);
            $t->json('levels')->nullable(); // resolved list of role ids
            $t->unsignedTinyInteger('current_level')->default(1);
            $t->string('status')->default('pending'); // pending, approved, rejected, cancelled
            $t->foreignId('maker_id')->constrained('users');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->text('result')->nullable();
            $t->timestamps();
            $t->index(['subject_type', 'subject_id']);
        });

        Schema::create('approval_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('level');
            $t->foreignId('user_id')->constrained();
            $t->string('action'); // approved, rejected
            $t->text('comments')->nullable();
            $t->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('event'); // created, updated, deleted, login, login_failed, approved, rejected, reversed, ...
            $t->string('module')->nullable()->index();
            $t->string('auditable_type')->nullable();
            $t->unsignedBigInteger('auditable_id')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('description')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['auditable_type', 'auditable_id']);
        });

        Schema::create('integration_credentials', function (Blueprint $t) {
            $t->id();
            $t->string('service'); // mpesa, sms, bank, ussd, crb, iprs
            $t->string('name');
            $t->string('environment')->default('sandbox'); // sandbox, production
            $t->text('secrets')->nullable(); // encrypted JSON
            $t->json('config')->nullable(); // non-secret config
            $t->date('expires_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('status')->default('unknown'); // online, offline, unknown
            $t->timestamp('last_checked_at')->nullable();
            $t->timestamps();
            $t->unique(['service', 'name']);
        });

        Schema::create('eod_runs', function (Blueprint $t) {
            $t->id();
            $t->date('business_date');
            $t->string('type')->default('eod'); // eod, eom, eoy
            $t->string('status')->default('running'); // running, completed, failed
            $t->json('jobs')->nullable(); // per-job results
            $t->text('exceptions')->nullable();
            $t->unsignedBigInteger('run_by')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['eod_runs', 'integration_credentials', 'audit_logs', 'approval_actions', 'approval_requests', 'approval_workflow_levels', 'approval_workflows', 'sod_rules', 'role_limits', 'role_user', 'permission_role', 'roles', 'permissions', 'number_sequences', 'lookups', 'holidays', 'financial_periods', 'cost_centres', 'branches', 'settings'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
