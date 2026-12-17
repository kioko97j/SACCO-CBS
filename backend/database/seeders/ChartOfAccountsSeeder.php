<?php

namespace Database\Seeders;

use App\Models\GlAccount;
use Illuminate\Database\Seeder;

/** Standard Kenyan SACCO chart of accounts aligned to SASRA return lines (System Admin can extend in GL Setup). */
class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        // code, name, type, category, header?, control?, manual?, liquid?, core?, sasra line, parent code
        $rows = [
            ['1000', 'ASSETS', 'asset', null, 1],
            ['1001', 'Cash and Cash Equivalents', 'asset', 'cash', 1, 0, 0, 0, 0, null, '1000'],
            ['1010', 'Cash in Vault - Head Office', 'asset', 'cash', 0, 1, 0, 1, 0, 'Cash on hand', '1001'],
            ['1020', 'Teller Tills - Head Office', 'asset', 'cash', 0, 1, 0, 1, 0, 'Cash on hand', '1001'],
            ['1030', 'Petty Cash', 'asset', 'cash', 0, 0, 1, 1, 0, 'Cash on hand', '1001'],
            ['1101', 'Bank - Co-operative Bank Current A/C', 'asset', 'cash', 0, 0, 1, 1, 0, 'Balances with banks', '1001'],
            ['1102', 'Bank - Equity Bank Collection A/C', 'asset', 'cash', 0, 0, 1, 1, 0, 'Balances with banks', '1001'],
            ['1110', 'M-Pesa Paybill (Utility)', 'asset', 'cash', 0, 1, 0, 1, 0, 'Balances with banks', '1001'],
            ['1120', 'M-Pesa B2C (Working)', 'asset', 'cash', 0, 1, 0, 1, 0, 'Balances with banks', '1001'],
            ['1150', 'Short-term Deposits with Banks', 'asset', 'investments', 0, 0, 1, 1, 0, 'Short term investments', '1001'],
            ['1200', 'Loans to Members', 'asset', 'loans', 1, 0, 0, 0, 0, null, '1000'],
            ['1210', 'Development Loans', 'asset', 'loans', 0, 1, 0, 0, 0, 'Gross loan portfolio', '1200'],
            ['1220', 'Emergency Loans', 'asset', 'loans', 0, 1, 0, 0, 0, 'Gross loan portfolio', '1200'],
            ['1230', 'School Fees Loans', 'asset', 'loans', 0, 1, 0, 0, 0, 'Gross loan portfolio', '1200'],
            ['1240', 'Instant Mobile Loans', 'asset', 'loans', 0, 1, 0, 0, 0, 'Gross loan portfolio', '1200'],
            ['1290', 'Loan Interest Receivable', 'asset', 'loans', 0, 1, 0, 0, 0, 'Interest receivable', '1200'],
            ['1410', 'Allowance for Loan Losses', 'asset', 'provisions', 0, 1, 0, 0, 0, 'Loan loss provision', '1200'],
            ['1500', 'Receivables', 'asset', 'clearing', 1, 0, 0, 0, 0, null, '1000'],
            ['1510', 'Check-off Receivable (Employer Clearing)', 'asset', 'clearing', 0, 1, 0, 0, 0, 'Other receivables', '1500'],
            ['1520', 'Other Receivables & Prepayments', 'asset', 'clearing', 0, 0, 1, 0, 0, 'Other receivables', '1500'],
            ['1600', 'Investments', 'asset', 'investments', 1, 0, 0, 0, 0, null, '1000'],
            ['1610', 'Investment in Co-operative Bank Shares', 'asset', 'investments', 0, 0, 1, 0, 0, 'Long term investments', '1600'],
            ['1620', 'Government Securities (Treasury Bills)', 'asset', 'investments', 0, 0, 1, 1, 0, 'Government securities', '1600'],
            ['1700', 'Property, Plant & Equipment', 'asset', 'ppe', 1, 0, 0, 0, 0, null, '1000'],
            ['1710', 'Land', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1720', 'Buildings', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1730', 'Motor Vehicles', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1740', 'Furniture & Fittings', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1750', 'Computers & ICT Equipment', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1761', 'Acc. Depreciation - Buildings', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1763', 'Acc. Depreciation - Motor Vehicles', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1764', 'Acc. Depreciation - Furniture', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],
            ['1765', 'Acc. Depreciation - Computers', 'asset', 'ppe', 0, 1, 0, 0, 0, 'Property and equipment', '1700'],

            ['2000', 'LIABILITIES', 'liability', null, 1],
            ['2001', 'Member Deposits & Savings', 'liability', 'deposits', 1, 0, 0, 0, 0, null, '2000'],
            ['2010', 'Member Deposits (Non-withdrawable)', 'liability', 'deposits', 0, 1, 0, 0, 0, 'Non-withdrawable deposits', '2001'],
            ['2050', 'FOSA Savings - Ordinary', 'liability', 'deposits', 0, 1, 0, 0, 0, 'Savings deposits', '2001'],
            ['2051', 'FOSA Savings - Target / Holiday', 'liability', 'deposits', 0, 1, 0, 0, 0, 'Savings deposits', '2001'],
            ['2052', 'FOSA Savings - Junior', 'liability', 'deposits', 0, 1, 0, 0, 0, 'Savings deposits', '2001'],
            ['2060', 'Fixed Deposits', 'liability', 'deposits', 0, 1, 0, 0, 0, 'Term deposits', '2001'],
            ['2200', 'Payables', 'liability', 'other_liabilities', 1, 0, 0, 0, 0, null, '2000'],
            ['2210', 'Interest on Deposits Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Interest payable', '2200'],
            ['2220', 'Interest on Savings Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Interest payable', '2200'],
            ['2230', 'Interest on Fixed Deposits Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Interest payable', '2200'],
            ['2240', 'Dividends Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Dividends payable', '2200'],
            ['2250', 'Member Refunds Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Other payables', '2200'],
            ['2310', 'Loan Insurance Premiums Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Other payables', '2200'],
            ['2410', 'Withholding Tax Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Tax payable', '2200'],
            ['2420', 'Excise Duty Payable', 'liability', 'other_liabilities', 0, 1, 0, 0, 0, 'Tax payable', '2200'],
            ['2430', 'Accrued Expenses', 'liability', 'other_liabilities', 0, 0, 1, 0, 0, 'Other payables', '2200'],
            ['2500', 'Suspense & Clearing', 'liability', 'suspense', 1, 0, 0, 0, 0, null, '2000'],
            ['2510', 'M-Pesa Suspense (Unidentified Receipts)', 'liability', 'suspense', 0, 1, 0, 0, 0, 'Other payables', '2500'],
            ['2520', 'Registration Fee Suspense (Applicants)', 'liability', 'suspense', 0, 1, 0, 0, 0, 'Other payables', '2500'],
            ['2530', 'Bank Suspense', 'liability', 'suspense', 0, 1, 0, 0, 0, 'Other payables', '2500'],
            ['2540', 'Check-off Suspense', 'liability', 'suspense', 0, 1, 0, 0, 0, 'Other payables', '2500'],
            ['2550', 'Interest in Suspense (Non-performing Loans)', 'liability', 'suspense', 0, 1, 0, 0, 0, 'Interest in suspense', '2500'],
            ['2700', 'External Borrowings', 'liability', 'borrowings', 0, 0, 1, 0, 0, 'Borrowings', '2000'],

            ['3000', 'EQUITY', 'equity', 'capital', 1],
            ['3010', 'Share Capital', 'equity', 'capital', 0, 1, 0, 0, 1, 'Share capital', '3000'],
            ['3100', 'Statutory Reserve', 'equity', 'capital', 0, 0, 1, 0, 1, 'Statutory reserve', '3000'],
            ['3110', 'General Reserve', 'equity', 'capital', 0, 0, 1, 0, 1, 'Other reserves', '3000'],
            ['3200', 'Retained Earnings', 'equity', 'capital', 0, 0, 1, 0, 1, 'Retained earnings', '3000'],
            ['3300', 'Revaluation Reserve', 'equity', 'capital', 0, 0, 1, 0, 0, 'Revaluation reserve', '3000'],

            ['4000', 'INCOME', 'income', 'income', 1],
            ['4010', 'Interest Income on Loans', 'income', 'income', 0, 1, 0, 0, 0, 'Interest on loans', '4000'],
            ['4050', 'Penalty Income', 'income', 'income', 0, 1, 0, 0, 0, 'Interest on loans', '4000'],
            ['4100', 'Fees & Commissions', 'income', 'income', 1, 0, 0, 0, 0, null, '4000'],
            ['4110', 'Loan Processing Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4120', 'Withdrawal & Transaction Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4130', 'Entrance / Registration Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4140', 'Ledger & Statement Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4150', 'Share Transfer Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4160', 'Exit & Closure Fees', 'income', 'income', 0, 1, 0, 0, 0, 'Fees and commissions', '4100'],
            ['4200', 'Investment Income', 'income', 'income', 0, 0, 1, 0, 0, 'Investment income', '4000'],
            ['4300', 'Bad Debts Recovered', 'income', 'income', 0, 1, 0, 0, 0, 'Other income', '4000'],
            ['4900', 'Gain / (Loss) on Disposal of Assets', 'income', 'income', 0, 1, 0, 0, 0, 'Other income', '4000'],
            ['4910', 'Teller Excess / Other Income', 'income', 'income', 0, 0, 1, 0, 0, 'Other income', '4000'],

            ['5000', 'EXPENSES', 'expense', 'expense', 1],
            ['5010', 'Interest on Member Deposits', 'expense', 'expense', 0, 1, 0, 0, 0, 'Interest expense', '5000'],
            ['5020', 'Interest on Savings', 'expense', 'expense', 0, 1, 0, 0, 0, 'Interest expense', '5000'],
            ['5030', 'Interest on Fixed Deposits', 'expense', 'expense', 0, 1, 0, 0, 0, 'Interest expense', '5000'],
            ['5110', 'Staff Salaries & Benefits', 'expense', 'expense', 0, 0, 1, 0, 0, 'Personnel costs', '5000'],
            ['5210', 'Rent & Rates', 'expense', 'expense', 0, 0, 1, 0, 0, 'Administrative costs', '5000'],
            ['5220', 'Electricity & Water', 'expense', 'expense', 0, 0, 1, 0, 0, 'Administrative costs', '5000'],
            ['5230', 'Printing & Stationery', 'expense', 'expense', 0, 0, 1, 0, 0, 'Administrative costs', '5000'],
            ['5240', 'Board & AGM Expenses', 'expense', 'expense', 0, 0, 1, 0, 0, 'Governance costs', '5000'],
            ['5250', 'Audit & SASRA Levy', 'expense', 'expense', 0, 0, 1, 0, 0, 'Governance costs', '5000'],
            ['5310', 'M-Pesa Transaction Charges', 'expense', 'expense', 0, 1, 0, 0, 0, 'Administrative costs', '5000'],
            ['5320', 'Bank Charges', 'expense', 'expense', 0, 0, 1, 0, 0, 'Administrative costs', '5000'],
            ['5330', 'SMS & Communication', 'expense', 'expense', 0, 0, 1, 0, 0, 'Administrative costs', '5000'],
            ['5410', 'Depreciation', 'expense', 'expense', 0, 1, 0, 0, 0, 'Depreciation', '5000'],
            ['5510', 'Loan Loss Provision Expense', 'expense', 'expense', 0, 1, 0, 0, 0, 'Provision for loan losses', '5000'],
            ['5610', 'Teller Shortages', 'expense', 'expense', 0, 1, 0, 0, 0, 'Other expenses', '5000'],
        ];
        foreach ($rows as $r) {
            [$code, $name, $type, $cat] = $r;
            $header = (bool) ($r[4] ?? 0);
            GlAccount::updateOrCreate(['code' => $code], [
                'name' => $name, 'type' => $type, 'category' => $cat, 'is_header' => $header, 'is_control' => (bool) ($r[5] ?? 0),
                'allow_manual' => ! $header && (bool) ($r[6] ?? 0), 'is_liquid_asset' => (bool) ($r[7] ?? 0), 'is_core_capital' => (bool) ($r[8] ?? 0),
                'sasra_line' => $r[9] ?? null, 'parent_id' => isset($r[10]) ? GlAccount::where('code', $r[10])->value('id') : null,
                'normal_balance' => in_array($type, ['asset', 'expense']) ? 'debit' : 'credit', 'is_active' => true,
            ]);
        }
        // Contra accounts carry the opposite normal balance
        GlAccount::whereIn('code', ['1410', '1761', '1763', '1764', '1765'])->update(['normal_balance' => 'credit']);
    }
}
