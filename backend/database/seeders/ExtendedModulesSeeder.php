<?php

namespace Database\Seeders;

use App\Models;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Setup data for modules 20-24 (HR & Payroll, Registry, Micro-credit, Stores, Cheques)
 * and the treasury additions. Safe to run more than once.
 */
class ExtendedModulesSeeder extends Seeder
{
    protected function gl(string $code): ?int
    {
        return Models\GlAccount::where('code', $code)->value('id');
    }

    public function run(): void
    {
        // ------------------------------------------------ GL accounts
        $parent = fn (string $c) => Models\GlAccount::where('code', $c)->value('id');
        $rows = [
            // code, name, type, category, sasra line, parent, manual
            ['1530', 'Cheques in Clearing', 'asset', 'clearing', 'Other receivables', '1500', false],
            ['1540', 'Stores & Stationery Stock', 'asset', 'clearing', 'Other receivables', '1500', false],
            ['2260', 'In-house Cheques Payable', 'liability', 'other_liabilities', 'Other payables', '2200', false],
            ['2270', 'Trade Payables (Suppliers)', 'liability', 'other_liabilities', 'Other payables', '2200', true],
            ['2440', 'PAYE Payable', 'liability', 'other_liabilities', 'Tax payable', '2200', true],
            ['2450', 'NSSF Payable', 'liability', 'other_liabilities', 'Other payables', '2200', true],
            ['2460', 'SHIF Payable', 'liability', 'other_liabilities', 'Other payables', '2200', true],
            ['2470', 'Affordable Housing Levy Payable', 'liability', 'other_liabilities', 'Tax payable', '2200', true],
            ['2480', 'Net Salaries Payable', 'liability', 'other_liabilities', 'Other payables', '2200', true],
            ['5120', 'Employer Statutory Contributions', 'expense', 'expense', 'Personnel costs', '5000', true],
            ['5130', 'Staff Allowances', 'expense', 'expense', 'Personnel costs', '5000', true],
        ];
        foreach ($rows as [$code, $name, $type, $cat, $line, $p, $manual]) {
            Models\GlAccount::updateOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'category' => $cat, 'is_header' => false, 'is_control' => ! $manual, 'allow_manual' => $manual,
                'is_liquid_asset' => false, 'is_core_capital' => false, 'sasra_line' => $line, 'parent_id' => $parent($p), 'normal_balance' => in_array($type, ['asset', 'expense']) ? 'debit' : 'credit', 'is_active' => true]);
        }

        // ------------------------------------------------ Settings
        $settings = [
            ['gl.cheques_clearing', $this->gl('1530'), 'gl', 'Cheques in clearing'],
            ['gl.inhouse_cheques_payable', $this->gl('2260'), 'gl', 'In-house cheques payable'],
            ['gl.trade_payables', $this->gl('2270'), 'gl', 'Trade payables (suppliers)'],
            ['gl.stores_stock', $this->gl('1540'), 'gl', 'Stores stock (default)'],
            ['gl.stores_expense', $this->gl('5230'), 'gl', 'Stores issued expense (default)'],
            ['gl.salaries_expense', $this->gl('5110'), 'gl', 'Salaries expense (default)'],
            ['gl.employer_contributions_expense', $this->gl('5120'), 'gl', 'Employer statutory contributions'],
            ['gl.paye_payable', $this->gl('2440'), 'gl', 'PAYE payable'],
            ['gl.nssf_payable', $this->gl('2450'), 'gl', 'NSSF payable'],
            ['gl.shif_payable', $this->gl('2460'), 'gl', 'SHIF payable'],
            ['gl.housing_levy_payable', $this->gl('2470'), 'gl', 'Housing levy payable'],
            ['gl.salaries_payable', $this->gl('2480'), 'gl', 'Net salaries payable (bank-paid staff)'],
            ['hr.paye_bands', [[24000, 10], [8333, 25], [467667, 30], [300000, 32.5], [null, 35]], 'json', 'PAYE monthly bands [band width KES, rate %]', 'Last band has no width (null). Check KRA rates each Finance Act.'],
            ['hr.personal_relief', 2400, 'number', 'Default personal relief (KES per month)', 'Copied into each new salary period'],
            ['hr.nssf_rate', 6, 'number', 'NSSF employee rate (%)'],
            ['hr.nssf_upper_limit', 108000, 'number', 'NSSF upper earnings limit (KES per month)', 'Check the current NSSF Act phase'],
            ['hr.employer_matches_nssf', true, 'boolean', 'Employer matches NSSF'],
            ['hr.shif_rate', 2.75, 'number', 'SHIF rate (% of gross)'],
            ['hr.shif_minimum', 300, 'number', 'SHIF minimum (KES per month)'],
            ['hr.shif_deductible', true, 'boolean', 'SHIF is deducted before PAYE'],
            ['hr.housing_levy_rate', 1.5, 'number', 'Affordable Housing Levy rate (% of gross)'],
            ['hr.housing_levy_deductible', true, 'boolean', 'Housing levy is deducted before PAYE'],
            ['hr.employer_matches_housing_levy', true, 'boolean', 'Employer matches the housing levy'],
            ['hr.min_net_pay_fraction', 0.3333, 'number', 'Warn when net pay is below this share of basic pay', '0.3333 = one third rule'],
            ['teller.withdrawal_notice_days', 1, 'number', 'Days\' notice for a cash withdrawal request'],
        ];
        foreach ($settings as $s) {
            [$key, $value, $type, $label] = $s;
            if ($value === null) {
                continue;
            }
            Models\Setting::firstOrCreate(['key' => $key], ['group' => explode('.', $key)[0], 'type' => $type, 'label' => $label, 'description' => $s[4] ?? null,
                'value' => is_array($value) ? json_encode($value) : (is_bool($value) ? ($value ? '1' : '0') : (string) $value)]);
        }
        app(\App\Services\SettingsService::class)->flush();

        foreach ([['inhouse_cheque', 'CHQ', 6], ['stock_movement', 'STK', 6], ['member_group', 'GRP', 5], ['apportionment', 'APP', 6]] as [$k, $p, $pad]) {
            Models\NumberSequence::firstOrCreate(['key' => $k], ['prefix' => $p, 'padding' => $pad, 'next_number' => 1, 'include_branch' => false]);
        }
        foreach ([['CHQ-WRITE', 'Cheque writing fee', 100, 'cheque_writing'], ['CHQ-UNPAID', 'Unpaid cheque commission', 1000, 'unpaid_cheque']] as [$code, $name, $amt, $event]) {
            Models\Charge::firstOrCreate(['code' => $code], ['name' => $name, 'calculation' => 'fixed', 'amount' => $amt, 'percentage' => 0, 'trigger' => 'event', 'event' => $event,
                'excise_applicable' => true, 'income_gl_id' => $this->gl('4120'), 'waiver_limit' => 5000, 'is_active' => true]);
        }

        // ------------------------------------------------ HR reference data
        $depts = [];
        foreach ([['REG', 'Registry', true, null], ['CRD', 'Credit', false, 'CRD'], ['FIN', 'Finance & Administration', false, 'FIN'], ['FOSA', 'FOSA Operations', false, 'FOSA'], ['HR', 'Human Resources', false, 'HQ'], ['ICT', 'ICT', false, 'HQ']] as [$c, $n, $reg, $cc]) {
            $depts[$c] = Models\Department::updateOrCreate(['code' => $c], ['name' => $n, 'is_registry' => $reg, 'cost_centre_id' => $cc ? Models\CostCentre::where('code', $cc)->value('id') : null, 'is_active' => true]);
        }
        $desig = [];
        foreach ([['Chief Executive Officer', null], ['Accountant', 2000000], ['Credit Officer', 500000], ['Teller', 300000], ['Senior Teller', 1000000], ['Customer Service Officer', 100000], ['Registry Clerk', 0], ['HR Officer', 0]] as [$n, $lim]) {
            $desig[$n] = Models\Designation::updateOrCreate(['name' => $n], ['transaction_limit' => $lim, 'is_active' => true]);
        }
        $heads = [];
        foreach ([
            ['BASIC', 'Basic Salary', 'earning', 'basic', true, '5110', 10], ['HOUSE', 'House Allowance', 'earning', 'allowance', true, '5130', 20],
            ['COMMUTE', 'Commuter Allowance', 'earning', 'allowance', true, '5130', 30], ['AIRTIME', 'Airtime Allowance', 'earning', 'allowance', true, '5130', 40],
            ['PAYE', 'PAYE', 'deduction', 'paye', false, '2440', 60], ['NSSF', 'NSSF', 'deduction', 'nssf', false, '2450', 61], ['SHIF', 'SHIF', 'deduction', 'shif', false, '2460', 62],
            ['AHL', 'Affordable Housing Levy', 'deduction', 'housing_levy', false, '2470', 63], ['SACCO-DEP', 'SACCO Deposits', 'deduction', 'member_deposit', false, null, 70],
            ['STAFF-LOAN', 'Staff Loan Repayment', 'deduction', 'loan_repayment', false, null, 71], ['WELFARE', 'Staff Welfare', 'deduction', 'other', false, '2430', 80],
        ] as [$code, $name, $type, $cat, $tax, $gl, $sort]) {
            $heads[$code] = Models\SalaryHead::updateOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'category' => $cat, 'is_taxable' => $tax, 'gl_account_id' => $gl ? $this->gl($gl) : null, 'sort' => $sort, 'is_active' => true]);
        }
        $groups = [];
        foreach ([
            'Job Group A' => [['BASIC', 'fixed', 35000], ['HOUSE', 'percent_of_basic', 15], ['COMMUTE', 'fixed', 3000], ['WELFARE', 'fixed', 200]],
            'Job Group B' => [['BASIC', 'fixed', 65000], ['HOUSE', 'percent_of_basic', 15], ['COMMUTE', 'fixed', 5000], ['AIRTIME', 'fixed', 1500], ['SACCO-DEP', 'fixed', 3000], ['WELFARE', 'fixed', 300]],
            'Job Group C' => [['BASIC', 'fixed', 150000], ['HOUSE', 'percent_of_basic', 20], ['COMMUTE', 'fixed', 10000], ['AIRTIME', 'fixed', 3000], ['SACCO-DEP', 'fixed', 5000], ['WELFARE', 'fixed', 500]],
        ] as $name => $lines) {
            $g = Models\SalaryGroup::updateOrCreate(['name' => $name], ['is_active' => true]);
            if (! $g->lines()->exists()) {
                foreach ($lines as [$h, $vt, $v]) {
                    $g->lines()->create(['salary_head_id' => $heads[$h]->id, 'value_type' => $vt, 'value' => $v, 'rounding' => 'none']);
                }
            }
            $groups[$name] = $g;
        }

        // ------------------------------------------------ Registry, micro-credit, stores, cheques
        foreach ([['Local Cheque', 3], ['Up-country Cheque', 5], ['Banker\'s Cheque', 1]] as [$n, $d]) {
            Models\ChequeType::updateOrCreate(['name' => $n], ['maturity_days' => $d, 'is_active' => true]);
        }
        foreach ([['R01', 'Insufficient funds', 'CHQ-UNPAID'], ['R02', 'Signature differs', 'CHQ-UNPAID'], ['R03', 'Post-dated', null], ['R04', 'Stale cheque', null], ['R05', 'Account closed', 'CHQ-UNPAID'], ['R06', 'Payment stopped by drawer', 'CHQ-UNPAID']] as [$c, $n, $ch]) {
            Models\UnpayReason::updateOrCreate(['code' => $c], ['name' => $n, 'charge_code' => $ch, 'is_active' => true]);
        }
        foreach ([['CIC General Insurance', '2310'], ['Jubilee Insurance', '2310']] as [$n, $gl]) {
            Models\Insurer::updateOrCreate(['name' => $n], ['city' => 'Nairobi', 'gl_account_id' => $this->gl($gl), 'is_active' => true]);
        }
        $cat = Models\InventoryCategory::updateOrCreate(['name' => 'Stationery'], ['stock_gl_id' => $this->gl('1540'), 'expense_gl_id' => $this->gl('5230'), 'is_active' => true]);
        Models\InventoryCategory::updateOrCreate(['name' => 'Cleaning Materials'], ['stock_gl_id' => $this->gl('1540'), 'expense_gl_id' => $this->gl('5230'), 'is_active' => true]);
        $piece = Models\UnitOfMeasure::updateOrCreate(['name' => 'Piece'], ['contains' => 1]);
        $ream = Models\UnitOfMeasure::updateOrCreate(['name' => 'Ream'], ['contains' => 500, 'base_unit_id' => $piece->id]);
        $box = Models\PackageType::updateOrCreate(['name' => 'Box'], ['remarks' => 'Cardboard box']);
        Models\PackageType::updateOrCreate(['name' => 'Carton'], []);

        if (! app()->isProduction() && env('SEED_DEMO_DATA', true)) {
            $this->demo($depts, $desig, $groups, $cat, $ream, $box);
        }
    }

    protected function demo(array $depts, array $desig, array $groups, $cat, $ream, $box): void
    {
        DB::transaction(function () use ($depts, $desig, $groups, $cat, $ream, $box) {
            $hq = Models\Branch::where('code', '01')->value('id');
            // Staff users become employees (department drives file receiving)
            $staff = [
                ['ceo', 'Jane', 'Wanjiku', 'FIN', 'Chief Executive Officer', 'Job Group C'], ['finance', 'Peter', 'Otieno', 'FIN', 'Accountant', 'Job Group B'],
                ['credit', 'Mary', 'Achieng', 'CRD', 'Credit Officer', 'Job Group B'], ['teller', 'Grace', 'Muthoni', 'FOSA', 'Teller', 'Job Group A'],
                ['supervisor', 'John', 'Kamau', 'FOSA', 'Senior Teller', 'Job Group B'], ['service', 'Lucy', 'Njeri', 'REG', 'Registry Clerk', 'Job Group A'],
            ];
            foreach ($staff as $i => [$username, $first, $last, $dept, $des, $group]) {
                $u = Models\User::where('username', $username)->first();
                $u?->update(['department_id' => $depts[$dept]->id]);
                $e = Models\Employee::firstOrCreate(['employee_no' => sprintf('EMP%04d', $i + 1)], [
                    'user_id' => $u?->id, 'first_name' => $first, 'last_name' => $last, 'id_number' => (string) (30000000 + $i), 'phone' => $u?->phone, 'email' => $u?->email,
                    'gender' => in_array($first, ['Peter', 'John']) ? 'male' : 'female', 'branch_id' => $hq, 'department_id' => $depts[$dept]->id, 'designation_id' => $desig[$des]->id,
                    'employment_type' => 'permanent', 'employment_date' => now()->subYears(2 + $i)->toDateString(), 'kra_pin' => 'A'.(100000000 + $i).'Z',
                    'nssf_no' => (string) (2000000 + $i), 'shif_no' => (string) (5000000 + $i), 'pay_mode' => 'bank', 'bank_name' => 'Co-operative Bank', 'bank_account_no' => '011'.(9000000 + $i),
                    'online_notifications' => in_array($username, ['supervisor', 'ceo']), 'status' => 'active',
                ]);
                Models\SalaryCard::firstOrCreate(['employee_id' => $e->id], ['salary_group_id' => $groups[$group]->id]);
            }
            Models\User::where('username', 'registry')->update(['department_id' => $depts['REG']->id]);
            Models\User::where('username', 'hr')->update(['department_id' => $depts['HR']->id]);
            $today = business_date();
            Models\SalaryPeriod::firstOrCreate(['year' => $today->year, 'month' => $today->month], ['tax_relief' => 2400, 'max_pension_relief' => 30000, 'status' => 'open']);

            // Registry: zones, stations, member files
            $employer = Models\Employer::first();
            $zone = Models\Zone::updateOrCreate(['code' => 'Z01'], ['name' => 'Nairobi Central', 'employer_id' => $employer?->id, 'division' => 'Head Office', 'is_active' => true]);
            $zone2 = Models\Zone::updateOrCreate(['code' => 'Z02'], ['name' => 'Rift Valley', 'employer_id' => $employer?->id, 'division' => 'Nakuru', 'is_active' => true]);
            $st1 = Models\Station::updateOrCreate(['code' => 'ST01'], ['name' => 'Ministry Headquarters', 'zone_id' => $zone->id, 'is_active' => true]);
            Models\Station::updateOrCreate(['code' => 'ST02'], ['name' => 'Nakuru County Office', 'zone_id' => $zone2->id, 'is_active' => true]);
            $members = Models\Member::where('status', 'active')->orderBy('id')->get();
            foreach ($members->take(4) as $m) {
                $m->update(['station_id' => $st1->id]);
            }
            if ($first = $members->first()) {
                Models\Delegate::firstOrCreate(['member_id' => $first->id], ['zone_id' => $zone->id, 'role' => 'delegate', 'elected_on' => $today->copy()->subYear()->toDateString(), 'term_ends' => $today->copy()->addYears(2)->toDateString()]);
            }
            foreach ($members as $m) {
                Models\MemberFile::firstOrCreate(['member_id' => $m->id], ['file_no' => $m->member_no, 'department_id' => $depts['REG']->id, 'status' => 'in_registry']);
            }

            // Micro-credit: an officer and a group
            $officer = Models\CreditOfficer::updateOrCreate(['code' => 'CO01'], ['name' => 'Mary Achieng', 'user_id' => Models\User::where('username', 'credit')->value('id'), 'phone' => '0711000111', 'branch_id' => $hq, 'is_active' => true]);
            $group = Models\MemberGroup::firstOrCreate(['group_no' => 'GRP00001'], ['name' => 'Tumaini Women Group', 'credit_officer_id' => $officer->id, 'branch_id' => $hq,
                'registration_date' => $today->copy()->subMonths(8)->toDateString(), 'meeting_day' => 'thursday', 'meeting_frequency' => 'weekly', 'meeting_place' => 'Kariobangi Social Hall']);
            Models\NumberSequence::where('key', 'member_group')->where('next_number', 1)->update(['next_number' => 2]);
            foreach ($members->take(4)->values() as $i => $m) {
                Models\MemberGroupMember::firstOrCreate(['member_group_id' => $group->id, 'member_id' => $m->id], ['role' => ['chairperson', 'secretary', 'treasurer', 'member'][$i], 'joined_on' => $group->registration_date]);
            }

            // Stores: a supplier and catalogue items
            $sup = Models\Supplier::updateOrCreate(['code' => 'SUP01'], ['name' => 'Office Mart Ltd', 'contact_person' => 'Ken Mwangi', 'phone' => '0722000333', 'kra_pin' => 'P051234567X', 'is_active' => true]);
            foreach ([['ST-A4', 'A4 Printing Paper (80gsm)', $ream->id, 10, 650], ['ST-PEN', 'Ball Pens (Blue)', null, 50, 15], ['ST-RCPT', 'Receipt Books', null, 20, 120]] as [$code, $name, $unit, $reorder, $cost]) {
                Models\InventoryItem::firstOrCreate(['code' => $code], ['name' => $name, 'inventory_category_id' => $cat->id, 'package_type_id' => $box->id, 'unit_id' => $unit, 'supplier_id' => $sup->id,
                    'reorder_point' => $reorder, 'max_order' => $reorder * 10, 'lead_days' => 3, 'average_cost' => $cost, 'is_active' => true]);
            }
        });
    }
}
