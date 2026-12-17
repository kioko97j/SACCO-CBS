<?php

/*
|--------------------------------------------------------------------------
| SACCO Core Banking System: module map
|--------------------------------------------------------------------------
| Every module is split into SETUP (System Administrator) and OPERATIONS
| (staff and members). Permissions are generated as
|     {module}.{screen}.{action}
| and seeded by PermissionSeeder. Roles get permissions from the System
| Administrator via the role permission matrix.
*/

$crud = ['view', 'create', 'edit', 'delete'];
$ve = ['view', 'edit'];

return [
    'skip_console_audit' => true,

    'actions' => ['view', 'create', 'edit', 'delete', 'approve', 'reverse', 'export', 'run'],

    'modules' => [
        'admin' => ['no' => 1, 'name' => 'System Administration', 'icon' => 'shield',
            'setup' => [
                'institution' => ['Institution Setup', $ve],
                'branches' => ['Branches & Agencies', $crud],
                'cost_centres' => ['Cost Centres', $crud],
                'periods' => ['Financial Periods', ['view', 'create', 'edit']],
                'holidays' => ['Holidays', $crud],
                'users' => ['Users', ['view', 'create', 'edit', 'delete', 'approve']],
                'roles' => ['Roles & Permissions', $crud],
                'role_limits' => ['Transaction Limits', $crud],
                'sod_rules' => ['Segregation of Duties', $crud],
                'workflows' => ['Approval Workflows', $crud],
                'numbering' => ['Numbering & Codes', $ve],
                'lookups' => ['Lookups', $crud],
                'security' => ['Security & Password Policy', $ve],
                'credentials' => ['Integration Credentials', ['view', 'create', 'edit']],
            ],
            'operations' => [
                'approvals' => ['Approval Inbox', ['view', 'approve']],
                'eod' => ['End of Day', ['view', 'run']],
                'audit' => ['Audit Trail', ['view', 'export']],
            ],
        ],
        'gl' => ['no' => 2, 'name' => 'General Ledger', 'icon' => 'book',
            'setup' => [
                'gl_accounts' => ['Chart of Accounts', $crud],
                'transaction_types' => ['Transaction Types', $crud],
                'posting_rules' => ['System GL Mapping', $ve],
                'budgets' => ['Budgets', ['view', 'create', 'edit', 'delete', 'approve']],
                'journal_templates' => ['Journal Templates', $crud],
            ],
            'operations' => [
                'journals' => ['Journals', ['view', 'create', 'approve', 'reverse', 'export']],
                'vouchers' => ['Payment Vouchers', ['view', 'create', 'approve']],
                'period_close' => ['Period Close', ['view', 'run']],
                'gl_inquiry' => ['GL Inquiry', ['view', 'export']],
            ],
        ],
        'members' => ['no' => 3, 'name' => 'Membership', 'icon' => 'users',
            'setup' => [
                'membership_settings' => ['Membership Parameters', $ve],
                'member_categories' => ['Member Categories', $crud],
            ],
            'operations' => [
                'members' => ['Members', ['view', 'create', 'edit', 'approve', 'export']],
                'member_exits' => ['Member Exits', ['view', 'create', 'approve']],
            ],
        ],
        'shares' => ['no' => 4, 'name' => 'Share Capital', 'icon' => 'pie',
            'setup' => ['share_products' => ['Share Products', $crud]],
            'operations' => [
                'share_purchase' => ['Buy Shares', ['create']],
                'share_transfers' => ['Share Transfers', ['view', 'create', 'approve']],
            ],
        ],
        'deposits' => ['no' => 5, 'name' => 'BOSA Deposits', 'icon' => 'piggy',
            'setup' => ['deposit_products' => ['Deposit Products', $crud]],
            'operations' => [
                'contributions' => ['Contributions Monitor', ['view', 'export']],
                'contribution_changes' => ['Contribution Variations', ['view', 'create', 'approve']],
                'standing_orders' => ['Standing Orders', ['view', 'create', 'edit']],
            ],
        ],
        'savings' => ['no' => 6, 'name' => 'FOSA Savings', 'icon' => 'wallet', 'fosa' => true,
            'setup' => ['savings_products' => ['Savings Products', $crud]],
            'operations' => [
                'savings_accounts' => ['Savings Accounts', ['view', 'create', 'edit']],
                'holds' => ['Holds & Liens', ['view', 'create', 'delete']],
                'transfers' => ['Internal Transfers', ['create']],
            ],
        ],
        'fd' => ['no' => 7, 'name' => 'Fixed Deposits', 'icon' => 'lock', 'fosa' => true,
            'setup' => ['fd_products' => ['FD Products', $crud]],
            'operations' => ['fixed_deposits' => ['Fixed Deposits', ['view', 'create', 'approve', 'edit']]],
        ],
        'loans' => ['no' => 8, 'name' => 'Loans', 'icon' => 'banknote',
            'setup' => [
                'loan_products' => ['Loan Products', $crud],
                'guarantor_settings' => ['Guarantor Rules', $ve],
                'insurers' => ['Insurers', $crud],
            ],
            'operations' => [
                'loan_applications' => ['Loan Applications', ['view', 'create', 'edit', 'export']],
                'appraisal' => ['Appraisal', ['view', 'edit']],
                'loan_approval' => ['Loan Approval', ['approve']],
                'disbursement' => ['Disbursement', ['view', 'create']],
                'repayments' => ['Repayments', ['create', 'reverse']],
                'restructure' => ['Rescheduling', ['create', 'approve']],
                'guarantors' => ['Guarantors', ['view', 'edit']],
            ],
        ],
        'collections' => ['no' => 9, 'name' => 'Collections & Provisioning', 'icon' => 'alert',
            'setup' => [
                'provisioning_classes' => ['Risk Classification Matrix', $crud],
                'collection_settings' => ['Collection Rules', $ve],
            ],
            'operations' => [
                'recovery' => ['Recovery Worklist', ['view', 'create']],
                'provisioning' => ['Provisioning Run', ['view', 'run', 'approve']],
                'writeoffs' => ['Write-offs', ['view', 'create', 'approve']],
                'guarantor_recovery' => ['Guarantor Recovery', ['create', 'approve']],
            ],
        ],
        'checkoff' => ['no' => 10, 'name' => 'Check-off', 'icon' => 'building',
            'setup' => ['employers' => ['Employers', $crud]],
            'operations' => ['checkoff_schedules' => ['Check-off Schedules', ['view', 'create', 'approve', 'export']]],
        ],
        'mpesa' => ['no' => 11, 'name' => 'M-Pesa', 'icon' => 'smartphone',
            'setup' => [
                'mpesa_shortcodes' => ['Shortcodes & Credentials', $crud],
                'mpesa_reference_codes' => ['Account Reference Codes', $crud],
                'mpesa_settings' => ['M-Pesa Rules & Limits', $ve],
            ],
            'operations' => [
                'mpesa_transactions' => ['M-Pesa Receipts', ['view', 'export']],
                'stk_push' => ['STK Push', ['view', 'create']],
                'suspense' => ['M-Pesa Suspense', ['view', 'create', 'approve']],
                'b2c' => ['B2C Payouts', ['view', 'create', 'approve']],
                'mpesa_reconciliation' => ['M-Pesa Reconciliation', ['view', 'create']],
            ],
        ],
        'bank' => ['no' => 12, 'name' => 'Bank Integration', 'icon' => 'landmark',
            'setup' => ['bank_accounts' => ['Bank Accounts', $crud]],
            'operations' => [
                'bank_statements' => ['Bank Statements', ['view', 'create']],
                'bank_reconciliation' => ['Bank Reconciliation', ['view', 'create', 'approve']],
                'outbound_payments' => ['Outbound Payments', ['view', 'create', 'approve']],
            ],
        ],
        'teller' => ['no' => 13, 'name' => 'Teller & Cash', 'icon' => 'coins',
            'setup' => [
                'vaults' => ['Vaults', $crud],
                'tills' => ['Tills', $crud],
                'teller_settings' => ['Teller Rules', $ve],
            ],
            'operations' => [
                'teller' => ['Teller Counter', ['view', 'create']],
                'till_management' => ['Till Open/Close', ['view', 'create', 'approve']],
                'cash_transfers' => ['Treasury & Cash Transfers', ['view', 'create', 'approve']],
                'withdrawal_notices' => ['Cash Withdrawal Requests', ['view', 'create', 'approve']],
            ],
        ],
        'channels' => ['no' => 14, 'name' => 'Digital Channels', 'icon' => 'globe',
            'setup' => ['channel_settings' => ['Channel Settings', $ve]],
            'operations' => ['channel_users' => ['Channel Users', ['view', 'edit']]],
        ],
        'dividends' => ['no' => 15, 'name' => 'Dividends & Interest', 'icon' => 'gift',
            'setup' => ['dividend_settings' => ['Dividend Parameters', $ve]],
            'operations' => ['dividend_runs' => ['Dividend Runs', ['view', 'create', 'approve', 'export']]],
        ],
        'charges' => ['no' => 16, 'name' => 'Fees, Charges & Taxes', 'icon' => 'receipt',
            'setup' => [
                'charges' => ['Charges', $crud],
                'tax_settings' => ['Tax Parameters', $ve],
            ],
            'operations' => ['waivers' => ['Charge Waivers', ['view', 'create', 'approve']]],
        ],
        'notifications' => ['no' => 17, 'name' => 'SMS & Notifications', 'icon' => 'message',
            'setup' => [
                'sms_templates' => ['Templates', $crud],
                'notification_settings' => ['Gateway & Rules', $ve],
            ],
            'operations' => [
                'messages' => ['Message Log', ['view', 'create']],
                'campaigns' => ['Bulk Campaigns', ['view', 'create', 'approve']],
            ],
        ],
        'assets' => ['no' => 18, 'name' => 'Fixed Assets', 'icon' => 'box',
            'setup' => ['asset_categories' => ['Asset Categories', $crud]],
            'operations' => [
                'fixed_assets' => ['Asset Register', ['view', 'create', 'edit', 'approve']],
                'depreciation' => ['Depreciation', ['view', 'run']],
            ],
        ],
        'reports' => ['no' => 19, 'name' => 'Reports & Returns', 'icon' => 'chart',
            'setup' => ['report_settings' => ['Dashboard & Report Settings', $ve]],
            'operations' => [
                'dashboard' => ['Dashboard', ['view']],
                'reports' => ['Reports', ['view', 'export']],
                'regulatory_returns' => ['SASRA Returns', ['view', 'export', 'approve']],
            ],
        ],
        'hr' => ['no' => 20, 'name' => 'Human Resources & Payroll', 'icon' => 'briefcase',
            'setup' => [
                'departments' => ['Departments', $crud],
                'designations' => ['Designations', $crud],
                'salary_heads' => ['Salary Heads', $crud],
                'salary_groups' => ['Salary Groups', $crud],
                'hr_settings' => ['Statutory Rates (PAYE, NSSF, SHIF, Housing Levy)', $ve],
            ],
            'operations' => [
                'employees' => ['Employees', ['view', 'create', 'edit', 'export']],
                'employee_documents' => ['Employee Documents', ['view', 'create', 'delete']],
                'salary_cards' => ['Salary Cards', $crud],
                'salary_periods' => ['Salary Periods', ['view', 'create', 'edit']],
                'payroll' => ['Salary Processing', ['view', 'run', 'approve']],
                'payslips' => ['Pay Slips', ['view', 'export']],
            ],
        ],
        'registry' => ['no' => 21, 'name' => 'Registry & File Tracking', 'icon' => 'folder',
            'setup' => [
                'zones' => ['Zones', $crud],
                'stations' => ['Stations', $crud],
            ],
            'operations' => [
                'station_linkage' => ['Station Linkage', ['view', 'edit']],
                'delegates' => ['Delegates & Directors', $crud],
                'file_tracking' => ['File Tracking', ['view', 'create', 'edit']],
            ],
        ],
        'microcredit' => ['no' => 22, 'name' => 'Micro-credit Groups', 'icon' => 'group',
            'setup' => ['credit_officers' => ['Credit Officers', $crud]],
            'operations' => [
                'groups' => ['Groups', ['view', 'create', 'edit']],
                'apportionment' => ['Apportionment', ['view', 'create']],
            ],
        ],
        'stores' => ['no' => 23, 'name' => 'Stores & Procurement', 'icon' => 'package',
            'setup' => [
                'suppliers' => ['Suppliers', $crud],
                'inventory_categories' => ['Inventory Categories', $crud],
                'package_types' => ['Package Types', $crud],
                'units_of_measure' => ['Units of Measure', $crud],
            ],
            'operations' => [
                'inventory' => ['Inventory Catalogue', ['view', 'create', 'edit']],
                'stock_movements' => ['Stock Receipts & Issues', ['view', 'create']],
            ],
        ],
        'cheques' => ['no' => 24, 'name' => 'Cheques & Clearing', 'icon' => 'cheque',
            'setup' => [
                'cheque_types' => ['Cheque Types', $crud],
                'unpay_reasons' => ['Unpay Reasons', $crud],
            ],
            'operations' => [
                'external_cheques' => ['External Cheques', ['view', 'create', 'edit']],
                'inhouse_cheques' => ['In-House Cheques', ['view', 'create', 'edit']],
                'cheque_books' => ['Cheque Books', ['view', 'create', 'edit']],
            ],
        ],
    ],

    /*
    | Default roles (spec section 3.2). The System Administrator edits these
    | in the role permission matrix. Patterns: "module.*", "*.view", exact codes.
    */
    'default_roles' => [
        'SYSADMIN' => ['System Administrator', ['*']],
        'CEO' => ['CEO / Manager', ['*.view', '*.approve', '*.export', 'reports.*']],
        'FINANCE' => ['Finance / Accountant', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'gl.*', 'bank.*', 'mpesa.*', 'dividends.*', 'checkoff.*', 'assets.*', 'charges.*', 'reports.*', 'members.members.view', 'admin.approvals.*', 'collections.provisioning.*', 'teller.cash_transfers.*', 'hr.payroll.view', 'hr.payslips.*', 'stores.*', 'cheques.*', 'microcredit.apportionment.*']],
        'CREDIT_OFFICER' => ['Credit Officer', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'loans.loan_applications.*', 'loans.appraisal.*', 'loans.guarantors.*', 'loans.disbursement.view', 'loans.repayments.create', 'loans.restructure.create', 'members.members.view', 'reports.reports.view', 'reports.dashboard.view', 'mpesa.stk_push.*', 'microcredit.*']],
        'CREDIT_MANAGER' => ['Credit Manager', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'loans.*', 'collections.*', 'members.members.view', 'admin.approvals.*', 'reports.*']],
        'CREDIT_COMMITTEE' => ['Credit Committee', ['loans.loan_applications.view', 'loans.appraisal.view', 'loans.loan_approval.approve', 'admin.approvals.*', 'reports.dashboard.view']],
        'BOARD' => ['Board', ['admin.approvals.*', 'loans.loan_applications.view', 'loans.loan_approval.approve', 'collections.writeoffs.*', 'reports.*']],
        'TELLER' => ['Teller / Cashier', ['teller.teller.*', 'teller.till_management.view', 'teller.till_management.create', 'teller.cash_transfers.view', 'teller.cash_transfers.create', 'members.members.view', 'savings.savings_accounts.view', 'shares.share_purchase.create', 'mpesa.stk_push.*', 'cheques.external_cheques.view', 'cheques.external_cheques.create', 'teller.withdrawal_notices.view', 'teller.withdrawal_notices.create']],
        'SENIOR_TELLER' => ['Senior Teller / Supervisor', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'teller.*', 'members.members.view', 'savings.*', 'admin.approvals.*', 'admin.eod.*', 'mpesa.suspense.*', 'mpesa.stk_push.*', 'cheques.*']],
        'CUSTOMER_SERVICE' => ['Customer Service', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'members.*', 'savings.savings_accounts.*', 'deposits.contribution_changes.*', 'deposits.standing_orders.*', 'channels.channel_users.*', 'notifications.messages.*', 'mpesa.stk_push.*', 'fd.fixed_deposits.view', 'fd.fixed_deposits.create', 'registry.station_linkage.*', 'registry.delegates.view', 'microcredit.groups.*', 'cheques.cheque_books.*', 'teller.withdrawal_notices.view', 'teller.withdrawal_notices.create']],
        'HR_MANAGER' => ['Human Resource Manager', ['registry.file_tracking.view', 'registry.file_tracking.edit', 'hr.*', 'reports.dashboard.view', 'members.members.view']],
        'REGISTRY' => ['Registry Clerk', ['registry.*', 'members.members.view']],
        'RECOVERY_OFFICER' => ['Recovery Officer', ['collections.recovery.*', 'collections.guarantor_recovery.create', 'loans.loan_applications.view', 'loans.guarantors.view', 'members.members.view', 'notifications.messages.*', 'mpesa.stk_push.*']],
        'AUDITOR' => ['Internal Auditor', ['*.view', '*.export']],
    ],
];
