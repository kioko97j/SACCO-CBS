<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\CheckoffSchedule;
use App\Models\Employer;
use App\Services\CheckoffService;
use Illuminate\Http\Request;

/** Module 10 Operations: expected schedules, actual upload, reconciliation and posting. */
class CheckoffController extends Controller
{
    public function __construct(protected CheckoffService $svc) {}

    public function index(Request $r)
    {
        $q = CheckoffSchedule::with('employer:id,code,name')->orderByDesc('year')->orderByDesc('month')->orderByDesc('id')
            ->when($r->query('employer_id'), fn ($q, $v) => $q->where('employer_id', $v));

        return $this->paginate($q, $r, ['status', 'type']);
    }

    public function show(Request $r, CheckoffSchedule $schedule)
    {
        $lines = $schedule->lines()->with('member:id,member_no,first_name,last_name')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))->orderBy('payroll_no')->get();
        $sum = fn ($k) => money($lines->sum($k));

        return response()->json(['schedule' => $schedule->load('employer'), 'lines' => $lines, 'totals' => ['expected' => $sum('expected_amount'), 'actual' => $sum('actual_amount'), 'variance' => $sum('variance')],
            'counts' => $lines->groupBy('status')->map->count()]);
    }

    public function generate(Request $r)
    {
        $d = $r->validate(['employer_id' => 'required|exists:employers,id', 'year' => 'required|integer', 'month' => 'required|integer|min:1|max:12']);

        return response()->json($this->svc->generateExpected(Employer::findOrFail($d['employer_id']), $d['year'], $d['month']), 201);
    }

    /** Export the expected schedule as CSV in the employer's layout (payroll_no, name, code, amount). */
    public function export(CheckoffSchedule $schedule)
    {
        $rows = $schedule->lines()->orderBy('payroll_no')->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['payroll_no', 'name', 'code', 'amount']);
            foreach ($rows as $l) {
                fputcsv($out, [$l->payroll_no, $l->name, $l->deduction_code, number_format($l->expected_amount, 2, '.', '')]);
            }
            fclose($out);
        }, "checkoff_{$schedule->employer->code}_{$schedule->year}_{$schedule->month}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Upload the employer's actual deductions (CSV: payroll_no,name,code,amount) or JSON rows. */
    public function upload(Request $r)
    {
        $d = $r->validate(['employer_id' => 'required|exists:employers,id', 'year' => 'required|integer', 'month' => 'required|integer|min:1|max:12',
            'file' => 'nullable|file|mimes:csv,txt|max:10240', 'rows' => 'nullable|array', 'bank_amount' => 'nullable|numeric', 'bank_reference' => 'nullable|string']);
        $rows = $d['rows'] ?? [];
        if ($r->hasFile('file')) {
            $fh = fopen($r->file('file')->getRealPath(), 'r');
            $head = array_map(fn ($h) => strtolower(trim($h)), fgetcsv($fh) ?: []);
            while (($line = fgetcsv($fh)) !== false) {
                if (count($line) === count($head)) {
                    $rows[] = array_combine($head, $line);
                }
            }
            fclose($fh);
        }
        if (! $rows) {
            throw new BusinessException('No deduction rows supplied.');
        }
        $s = $this->svc->uploadActual(Employer::findOrFail($d['employer_id']), $d['year'], $d['month'], $rows, isset($d['bank_amount']) ? (float) $d['bank_amount'] : null, $d['bank_reference'] ?? null);

        return response()->json(['message' => count($rows).' rows uploaded and reconciled.', 'schedule' => $s], 201);
    }

    public function submit(CheckoffSchedule $schedule)
    {
        if ($schedule->type !== 'actual' || ! in_array($schedule->status, ['matched', 'uploaded'])) {
            throw new BusinessException('Only reconciled actual schedules can be submitted for posting.');
        }
        $schedule->update(['status' => 'pending_approval']);
        $this->approvals()->submit('checkoff_posting', "Post check-off {$schedule->employer->name} ".sprintf('%02d/%d', $schedule->month, $schedule->year).' KES '.number_format($schedule->total_amount, 2),
            ['schedule_id' => $schedule->id], (float) $schedule->total_amount, $schedule);

        return $this->ok('Check-off posting submitted for approval.');
    }

    public function remittance(Request $r)
    {
        $d = $r->validate(['employer_id' => 'required|exists:employers,id', 'amount' => 'required|numeric|min:1', 'bank_gl_id' => 'required|exists:gl_accounts,id', 'reference' => 'required|string']);
        $this->svc->recordRemittance(Employer::findOrFail($d['employer_id']), (float) $d['amount'], (int) $d['bank_gl_id'], $d['reference']);

        return $this->ok('Remittance recorded');
    }
}
