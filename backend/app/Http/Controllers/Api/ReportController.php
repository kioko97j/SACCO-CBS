<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Illuminate\Http\Request;

/** Module 19 Operations: dashboard, report catalogue, run and CSV export. */
class ReportController extends Controller
{
    public function __construct(protected ReportService $svc) {}

    public function dashboard()
    {
        return response()->json($this->svc->dashboard());
    }

    public function catalogue()
    {
        $u = $this->user();
        $rows = collect($this->svc->catalogue())->filter(fn ($c) => $u->hasPermission($c[2].'.view'))
            ->map(fn ($c, $k) => ['key' => $k, 'title' => $c[0], 'group' => $c[1], 'params' => $c[3]])->values();

        return response()->json($rows);
    }

    protected function allowed(string $key): void
    {
        $cat = $this->svc->catalogue()[$key] ?? abort(404);
        $this->authorizePerm($cat[2].'.view');
    }

    public function run(Request $r, string $key)
    {
        $this->allowed($key);

        return response()->json($this->svc->run($key, $r->query()));
    }

    public function export(Request $r, string $key)
    {
        $this->allowed($key);
        $cat = $this->svc->catalogue()[$key];
        $this->authorizePerm($cat[2].'.export');
        $rep = $this->svc->run($key, $r->query());
        $this->user()->writeAudit('report_export', null, ['report' => $key, 'params' => $r->query()], "Exported {$rep['title']}");

        return response()->streamDownload(function () use ($rep) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [$rep['sacco'] ?? '', $rep['title'], 'Generated '.$rep['generated_at']]);
            fputcsv($out, array_column($rep['columns'], 'label'));
            foreach ($rep['rows'] as $row) {
                fputcsv($out, array_map(fn ($c) => is_scalar($row[$c['key']] ?? null) ? $row[$c['key']] : '', $rep['columns']));
            }
            if (! empty($rep['totals'])) {
                fputcsv($out, array_map(fn ($c) => $rep['totals'][$c['key']] ?? '', $rep['columns']));
            }
            fclose($out);
        }, "{$key}_".now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
