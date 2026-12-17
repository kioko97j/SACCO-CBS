<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Payslip;
use App\Models\SalaryPeriod;
use App\Services\PayrollService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Module 20 Operations: employees, employee documents, salary processing, close period, pay slips. */
class HrController extends Controller
{
    public function __construct(protected PayrollService $payroll) {}

    // ------------------------------------------------------------ Employees
    public function employees(Request $r)
    {
        $q = Employee::with('department:id,name', 'designation:id,name', 'branch:id,name')->orderBy('employee_no')
            ->when($r->query('department_id'), fn ($q, $v) => $q->where('department_id', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['employee_no', 'first_name', 'last_name', 'id_number', 'phone']);
    }

    public function employee(Employee $employee)
    {
        $employee->load('department:id,name', 'designation:id,name', 'branch:id,name', 'member:id,member_no,first_name,last_name', 'savingsAccount:id,account_no,name', 'salaryCard.group:id,name');

        return response()->json([
            'employee' => $employee,
            'documents' => EmployeeDocument::where('employee_id', $employee->id)->latest()->get(),
            'payslips' => Payslip::with('period:id,year,month')->where('employee_id', $employee->id)->latest('id')->limit(24)->get(),
            'user' => $employee->user_id ? \App\Models\User::find($employee->user_id, ['id', 'name', 'username']) : null,
        ]);
    }

    protected function validated(Request $r, ?Employee $e = null): array
    {
        $d = $r->validate([
            'member_id' => 'nullable|exists:members,id', 'user_id' => 'nullable|exists:users,id',
            'first_name' => 'required|string|max:60', 'last_name' => 'required|string|max:60', 'other_names' => 'nullable|string|max:60',
            'id_number' => ['nullable', 'string', 'max:30', Rule::unique('employees', 'id_number')->ignore($e?->id)], 'phone' => 'nullable|string|max:20', 'email' => 'nullable|email',
            'gender' => 'nullable|in:male,female', 'date_of_birth' => 'nullable|date|before:-15 years',
            'branch_id' => 'required|exists:branches,id', 'department_id' => 'required|exists:departments,id', 'designation_id' => 'required|exists:designations,id',
            'employment_type' => 'required|in:permanent,contract,casual,intern', 'employment_date' => 'required|date', 'contract_end_date' => 'nullable|date|after:employment_date',
            'blood_group' => 'nullable|in:A+,A-,B+,B-,AB+,AB-,O+,O-', 'kra_pin' => ['nullable', 'regex:/^[A-Z]\d{9}[A-Z]$/i'], 'nssf_no' => 'nullable|string|max:30', 'shif_no' => 'nullable|string|max:30',
            'pay_mode' => 'required|in:savings,bank', 'savings_account_id' => 'nullable|required_if:pay_mode,savings|exists:accounts,id',
            'bank_name' => 'nullable|required_if:pay_mode,bank|string', 'bank_account_no' => 'nullable|required_if:pay_mode,bank|string',
            'online_notifications' => 'boolean', 'is_locked' => 'boolean', 'status' => 'nullable|in:active,suspended,terminated', 'termination_date' => 'nullable|date', 'remarks' => 'nullable|string|max:255',
        ], ['kra_pin.regex' => 'KRA PIN format is A123456789Z.', 'date_of_birth.before' => 'Employee must be at least 15 years old.']);
        if (! empty($d['savings_account_id'])) {
            $acc = Account::findOrFail($d['savings_account_id']);
            if ($acc->product_type !== 'savings') {
                throw new BusinessException('Salary must be paid into a FOSA savings account.');
            }
            if (! empty($d['member_id']) && (int) $acc->member_id !== (int) $d['member_id']) {
                throw new BusinessException('The salary account must belong to the employee\'s own member record.');
            }
        }
        if (($d['status'] ?? null) === 'terminated' && empty($d['termination_date'])) {
            $d['termination_date'] = business_date()->toDateString();
        }

        return $d;
    }

    public function storeEmployee(Request $r)
    {
        $e = Employee::create($this->validated($r) + ['employee_no' => PayrollService::nextEmployeeNo()]);
        if ($e->user_id) {
            \App\Models\User::whereKey($e->user_id)->update(['department_id' => $e->department_id]);
        }

        return response()->json(['message' => "Employee {$e->employee_no} registered", 'employee' => $e], 201);
    }

    public function updateEmployee(Request $r, Employee $employee)
    {
        $employee->update($this->validated($r, $employee));
        if ($employee->user_id) {
            \App\Models\User::whereKey($employee->user_id)->update(['department_id' => $employee->department_id]);
        }

        return $this->ok('Employee updated');
    }

    // ------------------------------------------------------------ Documents (scanned PDF only)
    public function documents(Request $r)
    {
        $q = EmployeeDocument::query()->latest()->when($r->query('employee_id'), fn ($q, $v) => $q->where('employee_id', $v));
        $page = $this->paginate($q, $r, ['title', 'description']);
        $names = Employee::whereIn('id', $page->getCollection()->pluck('employee_id'))->get()->keyBy('id');
        $page->getCollection()->transform(fn ($d) => $d->setAttribute('employee', $names[$d->employee_id] ?? null));

        return $page;
    }

    public function storeDocument(Request $r)
    {
        $d = $r->validate(['employee_id' => 'required|exists:employees,id', 'title' => 'required|string|max:120', 'description' => 'nullable|string|max:255',
            'file' => 'required|file|mimes:pdf|max:10240'], ['file.mimes' => 'Upload a scanned copy in PDF format.']);
        $path = $r->file('file')->store("employees/{$d['employee_id']}", 'local');
        EmployeeDocument::create(['employee_id' => $d['employee_id'], 'title' => $d['title'], 'description' => $d['description'] ?? null, 'path' => $path,
            'original_name' => $r->file('file')->getClientOriginalName(), 'uploaded_by' => staff_id()]);

        return $this->ok('Document uploaded');
    }

    public function downloadDocument(EmployeeDocument $document)
    {
        return Storage::disk('local')->download($document->path, $document->original_name ?? basename($document->path));
    }

    public function destroyDocument(EmployeeDocument $document)
    {
        Storage::disk('local')->delete($document->path);
        $document->delete();

        return $this->ok('Document deleted');
    }

    // ------------------------------------------------------------ Payroll
    public function period(SalaryPeriod $period)
    {
        $slips = Payslip::with('employee:id,employee_no,first_name,last_name,other_names,department_id,branch_id')->where('salary_period_id', $period->id)->orderBy('employee_id')->get();

        return response()->json(['period' => $period, 'payslips' => $slips, 'totals' => [
            'count' => $slips->count(), 'gross' => money($slips->sum('gross')), 'paye' => money($slips->sum('paye')), 'deductions' => money($slips->sum('total_deductions')),
            'net' => money($slips->sum('net')), 'employer_cost' => money($slips->sum('employer_cost')), 'warnings' => $slips->where('status', 'warning')->count(),
        ], 'pending_close' => (bool) $this->approvals()->pendingFor('payroll_close', $period)]);
    }

    public function process(Request $r, SalaryPeriod $period)
    {
        $f = $r->validate(['salary_group_ids' => 'required|array|min:1', 'salary_group_ids.*' => 'integer|exists:salary_groups,id',
            'branch_ids' => 'nullable|array', 'branch_ids.*' => 'integer', 'department_ids' => 'nullable|array', 'department_ids.*' => 'integer']);
        $sum = $this->payroll->process($period, $f);

        return $this->ok("Processed {$sum['count']} payslips. Net pay KES ".number_format($sum['net'], 2).($sum['warnings'] ? " ({$sum['warnings']} need checking)" : ''), ['summary' => $sum]);
    }

    public function submitClose(Request $r, SalaryPeriod $period)
    {
        $d = $r->validate(['remarks' => 'nullable|string|max:255']);
        if ($period->status !== 'processed') {
            throw new BusinessException('Process the payroll before closing the period.');
        }
        if (Payslip::where('salary_period_id', $period->id)->where('net', '<', 0)->exists()) {
            throw new BusinessException('Some payslips have negative net pay. Fix them and process again.');
        }
        $net = (float) Payslip::where('salary_period_id', $period->id)->sum('net');
        $period->update(['status' => 'closing']);
        $this->approvals()->submit('payroll_close', "Post payroll and close {$period->label}: net pay KES ".number_format($net, 2), ['period_id' => $period->id, 'remarks' => $d['remarks'] ?? null], $net, $period);

        return $this->ok('Payroll submitted for approval. It is posted and the period closes when approved.');
    }

    public function payslips(Request $r)
    {
        $r->validate(['salary_period_id' => 'required|exists:salary_periods,id']);
        $q = Payslip::with('employee:id,employee_no,first_name,last_name,other_names')->where('salary_period_id', $r->query('salary_period_id'))->orderBy('employee_id');

        return $this->paginate($q, $r, [], 100);
    }

    public function payslip(Payslip $payslip)
    {
        $payslip->load('lines', 'period', 'employee.department:id,name', 'employee.designation:id,name', 'employee.branch:id,name');

        return response()->json($payslip->toArray() + ['institution' => setting('institution.name'), 'institution_address' => setting('institution.address')]);
    }
}
