<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\ChargeController;
use App\Http\Controllers\Api\ChequeController;
use App\Http\Controllers\Api\CheckoffController;
use App\Http\Controllers\Api\CollectionsController;
use App\Http\Controllers\Api\DividendController;
use App\Http\Controllers\Api\FdController;
use App\Http\Controllers\Api\GlController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\HrController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\MpesaCallbackController;
use App\Http\Controllers\Api\MpesaController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\RegistryController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\StoresController;
use App\Http\Controllers\Api\TellerController;
use App\Http\Controllers\Api\UssdController;
use App\Http\Controllers\Api\WithdrawalNoticeController;
use Illuminate\Support\Facades\Route;

/*
| Permission codes are {module}.{screen}.{action} (config/cbs.php).
| perm:a,b  = the user needs any one of the listed codes.
*/

// ---------------------------------------------------------------- Public
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('auth/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');

Route::prefix('mpesa')->middleware('mpesa.ip')->group(function () {
    Route::post('c2b/validation', [MpesaCallbackController::class, 'c2bValidation']);
    Route::post('c2b/confirmation', [MpesaCallbackController::class, 'c2bConfirmation']);
    Route::post('stk/callback', [MpesaCallbackController::class, 'stkCallback']);
    Route::post('b2c/result', [MpesaCallbackController::class, 'b2cResult']);
    Route::post('b2c/timeout', [MpesaCallbackController::class, 'b2cTimeout']);
    Route::post('balance/result', [MpesaCallbackController::class, 'balanceResult']);
    Route::post('{kind}/{event}', [MpesaCallbackController::class, 'genericResult'])->where('kind', 'status|reversal|balance');
});

Route::post('ussd', [UssdController::class, 'handle'])->middleware('throttle:120,1');

// ---------------------------------------------------------------- Member portal / app
Route::prefix('portal')->group(function () {
    Route::post('request-otp', [PortalController::class, 'requestOtp'])->middleware('throttle:5,1');
    Route::post('activate', [PortalController::class, 'activate'])->middleware('throttle:10,1');
    Route::post('login', [PortalController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware(['auth:sanctum', 'member'])->group(function () {
        Route::post('logout', [PortalController::class, 'logout']);
        Route::post('change-pin', [PortalController::class, 'changePin']);
        Route::get('me', [PortalController::class, 'me']);
        Route::get('accounts/{account}/statement', [PortalController::class, 'statement']);
        Route::get('loans/{loan}', [PortalController::class, 'loan']);
        Route::get('loan-products', [PortalController::class, 'loanProducts']);
        Route::post('eligibility', [PortalController::class, 'eligibility']);
        Route::post('loans', [PortalController::class, 'applyLoan']);
        Route::post('guarantees/{guarantee}', [PortalController::class, 'respondGuarantee']);
        Route::post('stk', [PortalController::class, 'stkPush'])->middleware('throttle:10,1');
        Route::post('withdraw', [PortalController::class, 'withdraw'])->middleware('throttle:10,1');
        Route::post('transfer', [PortalController::class, 'transfer']);
    });
});

// ---------------------------------------------------------------- Staff
Route::middleware(['auth:sanctum', 'staff'])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);
    Route::post('auth/unlock', [AuthController::class, 'unlock'])->middleware('throttle:10,1');
    Route::get('menu', [MenuController::class, 'index']);

    // Generic SETUP engine (permission checked per resource inside the controller)
    Route::get('setup/{resource}/schema', [SetupController::class, 'schema']);
    Route::get('setup/{resource}', [SetupController::class, 'index']);
    Route::get('setup/{resource}/{id}', [SetupController::class, 'show'])->whereNumber('id');
    Route::post('setup/{resource}', [SetupController::class, 'store']);
    Route::put('setup/{resource}/{id}', [SetupController::class, 'update'])->whereNumber('id');
    Route::delete('setup/{resource}/{id}', [SetupController::class, 'destroy'])->whereNumber('id');
    Route::get('options/{source}', [SetupController::class, 'options'])->where('source', '[a-z_:]+');
    Route::get('settings/{screen}', [SetupController::class, 'settings']);
    Route::put('settings/{screen}', [SetupController::class, 'saveSettings']);

    // ------------------------------------------------ 1. Administration
    Route::middleware('perm:admin.users.view')->get('users', [AdminController::class, 'users']);
    Route::middleware('perm:admin.users.view')->get('users/{user}', [AdminController::class, 'showUser']);
    Route::middleware('perm:admin.users.create')->post('users', [AdminController::class, 'storeUser']);
    Route::middleware('perm:admin.users.edit')->group(function () {
        Route::put('users/{user}', [AdminController::class, 'updateUser']);
        Route::post('users/{user}/reset-password', [AdminController::class, 'resetPassword']);
        Route::post('users/{user}/unlock', [AdminController::class, 'unlock']);
    });
    Route::middleware('perm:admin.roles.view')->group(function () {
        Route::get('roles', [AdminController::class, 'roles']);
        Route::get('roles/{role}/matrix', [AdminController::class, 'matrix']);
    });
    Route::middleware('perm:admin.roles.create')->post('roles', [AdminController::class, 'storeRole']);
    Route::middleware('perm:admin.roles.edit')->group(function () {
        Route::put('roles/{role}', [AdminController::class, 'updateRole']);
        Route::put('roles/{role}/matrix', [AdminController::class, 'saveMatrix']);
    });
    Route::middleware('perm:admin.roles.delete')->delete('roles/{role}', [AdminController::class, 'destroyRole']);

    // Approval inbox: anyone may see their own submissions; approving needs admin.approvals.approve (checked per item)
    Route::get('approvals', [AdminController::class, 'approvalList']);
    Route::get('approvals/{approval}', [AdminController::class, 'showApproval']);
    Route::post('approvals/{approval}/cancel', [AdminController::class, 'cancel']);
    Route::middleware('perm:admin.approvals.approve')->group(function () {
        Route::post('approvals/{approval}/approve', [AdminController::class, 'approve']);
        Route::post('approvals/{approval}/reject', [AdminController::class, 'reject']);
    });
    Route::middleware('perm:admin.eod.view')->get('eod', [AdminController::class, 'eodStatus']);
    Route::middleware('perm:admin.eod.run')->post('eod/run', [AdminController::class, 'eodRun']);
    Route::middleware('perm:admin.audit.view')->get('audit', [AdminController::class, 'audit']);

    // ------------------------------------------------ 2. General Ledger
    Route::middleware('perm:gl.journals.view')->group(function () {
        Route::get('journals', [GlController::class, 'journals']);
        Route::get('journals/{journal}', [GlController::class, 'showJournal']);
    });
    Route::middleware('perm:gl.journals.create')->post('journals', [GlController::class, 'storeJournal']);
    Route::middleware('perm:gl.journals.reverse')->post('journals/{journal}/reverse', [GlController::class, 'reverseJournal']);
    Route::middleware('perm:gl.vouchers.view')->get('vouchers', [GlController::class, 'vouchers']);
    Route::middleware('perm:gl.vouchers.create')->post('vouchers', [GlController::class, 'storeVoucher']);
    Route::middleware('perm:gl.period_close.view')->get('periods', [GlController::class, 'periods']);
    Route::middleware('perm:gl.period_close.run')->group(function () {
        Route::post('periods/{period}/close', [GlController::class, 'closePeriod']);
        Route::post('periods/{period}/reopen', [GlController::class, 'reopenPeriod']);
        Route::post('year-end', [GlController::class, 'closeYear']);
    });
    Route::middleware('perm:gl.gl_inquiry.view')->group(function () {
        Route::get('gl/chart', [GlController::class, 'chart']);
        Route::get('gl/{gl}/ledger', [GlController::class, 'ledger']);
    });

    // ------------------------------------------------ 3. Membership
    Route::get('members/lookup', [MemberController::class, 'lookup']); // any staff user (pickers)
    Route::middleware('perm:members.members.view')->group(function () {
        Route::get('members', [MemberController::class, 'index']);
        Route::get('members/{member}', [MemberController::class, 'show']);
        Route::get('member-documents/{document}', [MemberController::class, 'document']);
        Route::get('members/{member}/exit-computation', [MemberController::class, 'exitComputation']);
    });
    Route::middleware('perm:members.members.create')->group(function () {
        Route::post('members', [MemberController::class, 'store']);
        Route::post('members/duplicates', [MemberController::class, 'duplicates']);
    });
    Route::middleware('perm:members.members.edit')->group(function () {
        Route::put('members/{member}', [MemberController::class, 'update']);
        Route::post('members/{member}/status', [MemberController::class, 'setStatus']);
        Route::post('members/{member}/documents', [MemberController::class, 'uploadDocument']);
    });
    Route::middleware('perm:members.member_exits.view')->get('member-exits', [MemberController::class, 'exits']);
    Route::middleware('perm:members.member_exits.create')->group(function () {
        Route::post('members/{member}/exit', [MemberController::class, 'giveNotice']);
        Route::post('member-exits/{exit}/submit', [MemberController::class, 'submitExit']);
    });

    // ------------------------------------------------ 4-6. Shares, deposits, savings
    Route::middleware('perm:members.members.view,savings.savings_accounts.view')->group(function () {
        Route::get('accounts', [AccountController::class, 'index']);
        Route::get('accounts/{account}', [AccountController::class, 'show']);
        Route::get('accounts/{account}/statement', [AccountController::class, 'statement']);
    });
    Route::middleware('perm:savings.savings_accounts.create')->post('accounts', [AccountController::class, 'open']);
    Route::middleware('perm:savings.savings_accounts.edit')->post('accounts/{account}/status', [AccountController::class, 'setStatus']);
    Route::middleware('perm:savings.holds.view')->get('holds', [AccountController::class, 'holds']);
    Route::middleware('perm:savings.holds.create')->post('holds', [AccountController::class, 'placeHold']);
    Route::middleware('perm:savings.holds.delete')->post('holds/{hold}/release', [AccountController::class, 'releaseHold']);
    Route::middleware('perm:savings.transfers.create,shares.share_purchase.create')->post('transfers', [AccountController::class, 'transfer']);
    Route::middleware('perm:shares.share_transfers.view')->get('share-transfers', [AccountController::class, 'shareTransfers']);
    Route::middleware('perm:shares.share_transfers.create')->post('share-transfers', [AccountController::class, 'storeShareTransfer']);
    Route::middleware('perm:deposits.contributions.view')->get('contributions', [AccountController::class, 'contributions']);
    Route::middleware('perm:deposits.contribution_changes.view')->get('contribution-changes', [AccountController::class, 'contributionChanges']);
    Route::middleware('perm:deposits.contribution_changes.create')->post('contribution-changes', [AccountController::class, 'storeContributionChange']);
    Route::middleware('perm:deposits.standing_orders.view')->get('standing-orders', [AccountController::class, 'standingOrders']);
    Route::middleware('perm:deposits.standing_orders.create')->post('standing-orders', [AccountController::class, 'storeStandingOrder']);
    Route::middleware('perm:deposits.standing_orders.edit')->put('standing-orders/{order}', [AccountController::class, 'updateStandingOrder']);

    // ------------------------------------------------ 7. Fixed deposits
    Route::middleware('perm:fd.fixed_deposits.view')->group(function () {
        Route::get('fixed-deposits', [FdController::class, 'index']);
        Route::get('fixed-deposits/{fd}', [FdController::class, 'show']);
        Route::post('fixed-deposits/quote', [FdController::class, 'quote']);
    });
    Route::middleware('perm:fd.fixed_deposits.create')->post('fixed-deposits', [FdController::class, 'store']);
    Route::middleware('perm:fd.fixed_deposits.edit')->group(function () {
        Route::put('fixed-deposits/{fd}/instruction', [FdController::class, 'updateInstruction']);
        Route::post('fixed-deposits/{fd}/break', [FdController::class, 'requestBreak']);
    });

    // ------------------------------------------------ 8. Loans
    // Loan list is also used by payment pickers (teller, STK, transfers, M-Pesa/bank allocation)
    Route::middleware('perm:loans.loan_applications.view,teller.teller.create,mpesa.stk_push.create,savings.transfers.create,mpesa.suspense.create,bank.bank_statements.create')
        ->get('loans', [LoanController::class, 'index']);
    Route::middleware('perm:loans.loan_applications.view')->group(function () {
        Route::get('loans/{loan}', [LoanController::class, 'show'])->whereNumber('loan');
        Route::get('loan-products', [LoanController::class, 'products']);
        Route::post('loans/eligibility', [LoanController::class, 'eligibility']);
        Route::post('loans/calculator', [LoanController::class, 'calculator']);
        Route::get('loans/{loan}/settlement', [LoanController::class, 'settlement']);
    });
    Route::middleware('perm:loans.loan_applications.create')->group(function () {
        Route::post('loans', [LoanController::class, 'store']);
        Route::post('loans/{loan}/cancel', [LoanController::class, 'cancel']);
        Route::post('loans/{loan}/collateral', [LoanController::class, 'addCollateral']);
    });
    Route::middleware('perm:loans.guarantors.edit,loans.loan_applications.create')->group(function () {
        Route::post('loans/{loan}/guarantors', [LoanController::class, 'addGuarantor']);
        Route::post('guarantors/{guarantor}/respond', [LoanController::class, 'respondGuarantee']);
        Route::delete('guarantors/{guarantor}', [LoanController::class, 'removeGuarantor']);
    });
    Route::middleware('perm:loans.appraisal.edit')->group(function () {
        Route::post('loans/{loan}/appraise', [LoanController::class, 'appraise']);
        Route::post('loans/{loan}/submit', [LoanController::class, 'submit']);
        Route::post('loans/{loan}/recalculate', [LoanController::class, 'recalculate']);
    });
    Route::middleware('perm:loans.disbursement.create')->post('loans/{loan}/disburse', [LoanController::class, 'disburse']);
    Route::middleware('perm:loans.repayments.create')->group(function () {
        Route::post('loans/{loan}/repay', [LoanController::class, 'repay']);
        Route::post('loans/{loan}/payoff', [LoanController::class, 'payoff']);
    });
    Route::middleware('perm:loans.restructure.create')->post('loans/{loan}/restructure', [LoanController::class, 'requestRestructure']);

    // ------------------------------------------------ 9. Collections
    Route::middleware('perm:collections.recovery.view')->group(function () {
        Route::get('collections/worklist', [CollectionsController::class, 'worklist']);
        Route::get('collections/{loan}/actions', [CollectionsController::class, 'actions']);
        Route::get('collections/{loan}/guarantor-plan', [CollectionsController::class, 'guarantorPlan']);
    });
    Route::middleware('perm:collections.recovery.create')->group(function () {
        Route::post('collections/{loan}/actions', [CollectionsController::class, 'storeAction']);
        Route::post('collections/{loan}/officer', [CollectionsController::class, 'assignOfficer']);
    });
    Route::middleware('perm:collections.provisioning.view')->get('provision-runs', [CollectionsController::class, 'provisionRuns']);
    Route::middleware('perm:collections.provisioning.run')->group(function () {
        Route::post('provision-runs', [CollectionsController::class, 'computeProvisions']);
        Route::post('provision-runs/{run}/submit', [CollectionsController::class, 'submitProvisions']);
    });
    Route::middleware('perm:collections.writeoffs.view')->get('writeoffs', [CollectionsController::class, 'writeoffs']);
    Route::middleware('perm:collections.writeoffs.create')->post('collections/{loan}/writeoff', [CollectionsController::class, 'proposeWriteoff']);
    Route::middleware('perm:collections.guarantor_recovery.create')->group(function () {
        Route::post('collections/{loan}/guarantor-recovery', [CollectionsController::class, 'submitGuarantorRecovery']);
        Route::post('collections/{loan}/offset', [CollectionsController::class, 'submitOffset']);
    });

    // ------------------------------------------------ 10. Check-off
    Route::middleware('perm:checkoff.checkoff_schedules.view')->group(function () {
        Route::get('checkoff', [CheckoffController::class, 'index']);
        Route::get('checkoff/{schedule}', [CheckoffController::class, 'show']);
    });
    Route::middleware('perm:checkoff.checkoff_schedules.export')->get('checkoff/{schedule}/export', [CheckoffController::class, 'export']);
    Route::middleware('perm:checkoff.checkoff_schedules.create')->group(function () {
        Route::post('checkoff/generate', [CheckoffController::class, 'generate']);
        Route::post('checkoff/upload', [CheckoffController::class, 'upload']);
        Route::post('checkoff/{schedule}/submit', [CheckoffController::class, 'submit']);
        Route::post('checkoff/remittance', [CheckoffController::class, 'remittance']);
    });

    // ------------------------------------------------ 11. M-Pesa
    Route::middleware('perm:mpesa.mpesa_transactions.view')->group(function () {
        Route::get('mpesa/overview', [MpesaController::class, 'overview']);
        Route::get('mpesa/transactions', [MpesaController::class, 'transactions']);
        Route::get('mpesa/transactions/{tx}', [MpesaController::class, 'show']);
    });
    Route::middleware('perm:mpesa.stk_push.create')->group(function () {
        Route::post('mpesa/stk', [MpesaController::class, 'stkPush']);
        Route::post('mpesa/stk/{stk}/query', [MpesaController::class, 'stkQuery']);
    });
    Route::middleware('perm:mpesa.stk_push.view')->get('mpesa/stk', [MpesaController::class, 'stkRequests']);
    Route::middleware('perm:mpesa.suspense.view')->get('mpesa/transactions/{tx}/suggestions', [MpesaController::class, 'suggestions']);
    Route::middleware('perm:mpesa.suspense.create')->group(function () {
        Route::post('mpesa/transactions/{tx}/allocate', [MpesaController::class, 'allocate']);
        Route::post('mpesa/transactions/{tx}/refund', [MpesaController::class, 'refund']);
    });
    Route::middleware('perm:mpesa.b2c.view')->group(function () {
        Route::get('mpesa/b2c', [MpesaController::class, 'b2c']);
        Route::post('mpesa/b2c/{b2c}/status', [MpesaController::class, 'b2cStatus']);
    });
    Route::middleware('perm:mpesa.b2c.create')->post('mpesa/withdraw', [MpesaController::class, 'withdraw']);
    Route::middleware('perm:mpesa.mpesa_shortcodes.edit')->group(function () {
        Route::post('mpesa/shortcodes/{shortcode}/register-urls', [MpesaController::class, 'registerUrls']);
        Route::post('mpesa/shortcodes/{shortcode}/balance', [MpesaController::class, 'balance']);
    });
    Route::middleware('perm:mpesa.mpesa_reconciliation.view')->get('mpesa/reconciliation', [MpesaController::class, 'reconciliation']);
    Route::middleware('perm:mpesa.mpesa_reconciliation.create')->group(function () {
        Route::post('mpesa/statement', [MpesaController::class, 'uploadStatement']);
        Route::post('mpesa/statement/{line}/recover', [MpesaController::class, 'recoverLine']);
        Route::post('mpesa/simulate', [MpesaController::class, 'simulate']);
    });

    // ------------------------------------------------ 12. Bank
    Route::middleware('perm:bank.bank_statements.view')->get('bank/lines', [BankController::class, 'lines']);
    Route::middleware('perm:bank.bank_statements.create')->group(function () {
        Route::post('bank/import', [BankController::class, 'import']);
        Route::post('bank/lines/{line}/allocate', [BankController::class, 'allocate']);
    });
    Route::middleware('perm:bank.bank_reconciliation.view')->group(function () {
        Route::get('bank/reconciliations', [BankController::class, 'reconciliations']);
        Route::get('bank/reconciliations/{rec}', [BankController::class, 'showReconciliation']);
    });
    Route::middleware('perm:bank.bank_reconciliation.create')->group(function () {
        Route::post('bank/reconciliations', [BankController::class, 'reconcile']);
        Route::post('bank/reconciliations/{rec}/submit', [BankController::class, 'submitReconciliation']);
    });
    Route::middleware('perm:bank.outbound_payments.view')->get('bank/outbound', [BankController::class, 'outbound']);
    Route::middleware('perm:bank.outbound_payments.create')->group(function () {
        Route::post('bank/outbound/export', [BankController::class, 'exportBatch']);
        Route::post('bank/outbound/{payment}/mark', [BankController::class, 'markOutbound']);
    });

    // ------------------------------------------------ 13. Teller
    Route::middleware('perm:teller.teller.view')->group(function () {
        Route::get('teller/my-till', [TellerController::class, 'myTill']);
        Route::get('teller/receipts/{tx}', [TellerController::class, 'receipt']);
        Route::post('teller/quote-withdrawal', [TellerController::class, 'quoteWithdrawal']);
    });
    Route::middleware('perm:teller.teller.create')->group(function () {
        Route::post('teller/deposit', [TellerController::class, 'deposit']);
        Route::post('teller/withdraw', [TellerController::class, 'withdraw']);
    });
    Route::middleware('perm:teller.till_management.create')->group(function () {
        Route::post('teller/open', [TellerController::class, 'open']);
        Route::post('teller/close', [TellerController::class, 'close']);
    });
    Route::middleware('perm:teller.till_management.view')->group(function () {
        Route::get('teller/overview', [TellerController::class, 'overview']);
        Route::get('teller/journal', [TellerController::class, 'journal']);
    });
    Route::middleware('perm:teller.cash_transfers.create')->group(function () {
        Route::post('teller/transfers', [TellerController::class, 'requestTransfer']);
        Route::post('teller/transfers/{transfer}/confirm', [TellerController::class, 'confirmTransfer']);
        Route::post('teller/transfers/{transfer}/reject', [TellerController::class, 'rejectTransfer']);
    });
    Route::middleware('perm:teller.cash_transfers.view')->group(function () {
        Route::get('teller/transfers', [TellerController::class, 'transfers']);
        Route::get('teller/transfers/{transfer}/slip', [TellerController::class, 'transferSlip']);
    });
    Route::middleware('perm:teller.withdrawal_notices.view')->get('withdrawal-notices', [WithdrawalNoticeController::class, 'index']);
    Route::middleware('perm:teller.withdrawal_notices.create')->post('withdrawal-notices', [WithdrawalNoticeController::class, 'store']);
    Route::middleware('perm:teller.withdrawal_notices.approve,teller.withdrawal_notices.create')->post('withdrawal-notices/{notice}/decide', [WithdrawalNoticeController::class, 'decide']);

    // ------------------------------------------------ 14. Channels (staff side)
    Route::middleware('perm:channels.channel_users.view')->group(function () {
        Route::get('channel-users', [ChannelController::class, 'index']);
        Route::get('channel-sessions', [ChannelController::class, 'sessions']);
    });
    Route::middleware('perm:channels.channel_users.edit')->group(function () {
        Route::post('channel-users/{user}/status', [ChannelController::class, 'setStatus']);
        Route::post('channel-users/{user}/reset-pin', [ChannelController::class, 'resetPin']);
    });

    // ------------------------------------------------ 15. Dividends
    Route::middleware('perm:dividends.dividend_runs.view')->group(function () {
        Route::get('dividends', [DividendController::class, 'index']);
        Route::get('dividends/{run}', [DividendController::class, 'show']);
    });
    Route::middleware('perm:dividends.dividend_runs.export')->get('dividends/{run}/export', [DividendController::class, 'export']);
    Route::middleware('perm:dividends.dividend_runs.create')->group(function () {
        Route::post('dividends', [DividendController::class, 'compute']);
        Route::post('dividends/{run}/submit', [DividendController::class, 'submit']);
        Route::post('dividends/{run}/payout', [DividendController::class, 'payout']);
    });

    // ------------------------------------------------ 16. Charges
    Route::post('charges/calculate', [ChargeController::class, 'calculate']);
    Route::middleware('perm:charges.waivers.view')->get('waivers', [ChargeController::class, 'waivers']);
    Route::middleware('perm:charges.waivers.create')->post('waivers', [ChargeController::class, 'storeWaiver']);

    // ------------------------------------------------ 17. Notifications
    Route::middleware('perm:notifications.messages.view')->get('messages', [NotificationController::class, 'log']);
    Route::middleware('perm:notifications.messages.create')->group(function () {
        Route::post('messages', [NotificationController::class, 'send']);
        Route::post('messages/{log}/resend', [NotificationController::class, 'resend']);
    });
    Route::middleware('perm:notifications.campaigns.view')->get('campaigns', [NotificationController::class, 'campaigns']);
    Route::middleware('perm:notifications.campaigns.create')->post('campaigns', [NotificationController::class, 'storeCampaign']);

    // ------------------------------------------------ 18. Fixed assets
    Route::middleware('perm:assets.fixed_assets.view')->group(function () {
        Route::get('assets', [AssetController::class, 'index']);
        Route::get('assets/{asset}', [AssetController::class, 'show']);
    });
    Route::middleware('perm:assets.fixed_assets.create')->post('assets', [AssetController::class, 'store']);
    Route::middleware('perm:assets.fixed_assets.edit')->group(function () {
        Route::put('assets/{asset}', [AssetController::class, 'update']);
        Route::post('assets/{asset}/verify', [AssetController::class, 'verify']);
        Route::post('assets/{asset}/dispose', [AssetController::class, 'dispose']);
    });
    Route::middleware('perm:assets.depreciation.run')->post('assets/depreciate', [AssetController::class, 'depreciate']);

    // ------------------------------------------------ 19. Reports
    Route::middleware('perm:reports.dashboard.view')->get('dashboard', [ReportController::class, 'dashboard']);
    Route::get('reports', [ReportController::class, 'catalogue']);
    Route::get('reports/{key}', [ReportController::class, 'run']);
    Route::get('reports/{key}/export', [ReportController::class, 'export']);

    // ------------------------------------------------ 20. Human Resources & Payroll
    Route::middleware('perm:hr.employees.view,hr.salary_cards.view,hr.employee_documents.view')->group(function () {
        Route::get('hr/employees', [HrController::class, 'employees']);
        Route::get('hr/employees/{employee}', [HrController::class, 'employee']);
    });
    Route::middleware('perm:hr.employees.create')->post('hr/employees', [HrController::class, 'storeEmployee']);
    Route::middleware('perm:hr.employees.edit')->put('hr/employees/{employee}', [HrController::class, 'updateEmployee']);
    Route::middleware('perm:hr.employee_documents.view')->group(function () {
        Route::get('hr/documents', [HrController::class, 'documents']);
        Route::get('hr/documents/{document}/download', [HrController::class, 'downloadDocument']);
    });
    Route::middleware('perm:hr.employee_documents.create')->post('hr/documents', [HrController::class, 'storeDocument']);
    Route::middleware('perm:hr.employee_documents.delete')->delete('hr/documents/{document}', [HrController::class, 'destroyDocument']);
    Route::middleware('perm:hr.payroll.view,hr.payslips.view')->get('hr/payroll/{period}', [HrController::class, 'period']);
    Route::middleware('perm:hr.payroll.run')->group(function () {
        Route::post('hr/payroll/{period}/process', [HrController::class, 'process']);
        Route::post('hr/payroll/{period}/close', [HrController::class, 'submitClose']);
    });
    Route::middleware('perm:hr.payslips.view')->group(function () {
        Route::get('hr/payslips', [HrController::class, 'payslips']);
        Route::get('hr/payslips/{payslip}', [HrController::class, 'payslip']);
    });

    // ------------------------------------------------ 21. Registry & file tracking
    Route::middleware('perm:registry.station_linkage.view')->get('registry/station-members', [RegistryController::class, 'stationMembers']);
    Route::middleware('perm:registry.station_linkage.edit')->post('registry/station-link', [RegistryController::class, 'link']);
    Route::middleware('perm:registry.file_tracking.view')->group(function () {
        Route::get('registry/files', [RegistryController::class, 'catalogue']);
        Route::get('registry/files/{file}/history', [RegistryController::class, 'history']);
        Route::get('registry/incoming', [RegistryController::class, 'incoming']);
    });
    Route::middleware('perm:registry.file_tracking.create')->post('registry/dispatch', [RegistryController::class, 'dispatch']);
    Route::middleware('perm:registry.file_tracking.edit')->group(function () {
        Route::post('registry/receive', [RegistryController::class, 'receive']);
        Route::post('registry/recall', [RegistryController::class, 'recall']);
    });

    // ------------------------------------------------ 22. Micro-credit groups
    Route::middleware('perm:microcredit.groups.view,microcredit.apportionment.view')->group(function () {
        Route::get('groups', [GroupController::class, 'index']);
        Route::get('groups/{group}', [GroupController::class, 'show']);
    });
    Route::middleware('perm:microcredit.groups.create')->post('groups', [GroupController::class, 'store']);
    Route::middleware('perm:microcredit.groups.edit')->group(function () {
        Route::put('groups/{group}', [GroupController::class, 'update']);
        Route::post('groups/{group}/members', [GroupController::class, 'addMember']);
        Route::delete('groups/{group}/members/{member}', [GroupController::class, 'removeMember']);
    });
    Route::middleware('perm:microcredit.apportionment.view')->get('apportionments', [GroupController::class, 'apportionments']);
    Route::middleware('perm:microcredit.apportionment.create')->post('groups/{group}/apportion', [GroupController::class, 'apportion']);

    // ------------------------------------------------ 23. Stores & procurement
    Route::middleware('perm:stores.inventory.view,stores.stock_movements.view')->get('stores/items', [StoresController::class, 'items']);
    Route::middleware('perm:stores.inventory.create')->post('stores/items', [StoresController::class, 'storeItem']);
    Route::middleware('perm:stores.inventory.edit')->put('stores/items/{item}', [StoresController::class, 'updateItem']);
    Route::middleware('perm:stores.stock_movements.view')->get('stores/movements', [StoresController::class, 'movements']);
    Route::middleware('perm:stores.stock_movements.create')->post('stores/movements', [StoresController::class, 'storeMovement']);

    // ------------------------------------------------ 24. Cheques & clearing
    Route::middleware('perm:cheques.external_cheques.view')->get('cheques/external', [ChequeController::class, 'external']);
    Route::middleware('perm:cheques.external_cheques.create')->post('cheques/external', [ChequeController::class, 'deposit']);
    Route::middleware('perm:cheques.external_cheques.edit')->group(function () {
        Route::post('cheques/external/bank', [ChequeController::class, 'bank']);
        Route::post('cheques/external/clearance', [ChequeController::class, 'clearance']);
    });
    Route::middleware('perm:cheques.inhouse_cheques.view')->group(function () {
        Route::get('cheques/inhouse', [ChequeController::class, 'inhouse']);
        Route::get('cheques/inhouse/{cheque}', [ChequeController::class, 'show']);
    });
    Route::middleware('perm:cheques.inhouse_cheques.create')->post('cheques/inhouse', [ChequeController::class, 'write']);
    Route::middleware('perm:cheques.inhouse_cheques.edit')->group(function () {
        Route::post('cheques/inhouse/{cheque}/print', [ChequeController::class, 'print']);
        Route::post('cheques/inhouse/{cheque}/paid', [ChequeController::class, 'paid']);
        Route::post('cheques/inhouse/{cheque}/cancel', [ChequeController::class, 'cancel']);
    });
    Route::middleware('perm:cheques.cheque_books.view')->get('cheque-books', [ChequeController::class, 'books']);
    Route::middleware('perm:cheques.cheque_books.create')->post('cheque-books', [ChequeController::class, 'issueBook']);
    Route::middleware('perm:cheques.cheque_books.edit')->post('cheque-books/{book}/cancel', [ChequeController::class, 'cancelBook']);
});
