<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\AssetDepreciation;
use App\Models\FixedAsset;
use App\Services\AssetService;
use Illuminate\Http\Request;

/** Module 18 Operations: asset register, acquisition and disposal (approved), depreciation runs, verification. */
class AssetController extends Controller
{
    public function __construct(protected AssetService $svc) {}

    public function index(Request $r)
    {
        $q = FixedAsset::with('category:id,name', 'branch:id,name')->orderBy('tag_no')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));
        $page = $this->paginate($q, $r, ['tag_no', 'name', 'serial_no', 'location']);
        $page->getCollection()->transform(fn ($a) => $a->setAttribute('nbv', money($a->cost + $a->revaluation_amount - $a->accumulated_depreciation))->setAttribute('monthly_charge', $this->svc->monthlyCharge($a)));

        return $page;
    }

    public function show(FixedAsset $asset)
    {
        return response()->json(['asset' => $asset->load('category', 'branch:id,name'), 'depreciation' => AssetDepreciation::where('fixed_asset_id', $asset->id)->orderByDesc('period_date')->get()]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['name' => 'required|string', 'asset_category_id' => 'required|exists:asset_categories,id', 'acquisition_date' => 'required|date', 'cost' => 'required|numeric|min:1',
            'residual_value' => 'nullable|numeric|min:0', 'branch_id' => 'nullable|exists:branches,id', 'location' => 'nullable|string', 'custodian_id' => 'nullable|exists:users,id',
            'serial_no' => 'nullable|string', 'supplier' => 'nullable|string', 'payment_gl_id' => 'required|exists:gl_accounts,id']);
        $gl = $d['payment_gl_id'];
        unset($d['payment_gl_id']);
        $this->approvals()->submit('asset_acquisition', "Acquire {$d['name']} KES ".number_format($d['cost'], 2), ['asset' => $d, 'payment_gl' => $gl], (float) $d['cost']);

        return $this->ok('Acquisition submitted for approval.');
    }

    public function update(Request $r, FixedAsset $asset)
    {
        $asset->update($r->validate(['location' => 'nullable|string', 'custodian_id' => 'nullable|exists:users,id', 'branch_id' => 'nullable|exists:branches,id', 'serial_no' => 'nullable|string']));

        return response()->json($asset);
    }

    public function verify(FixedAsset $asset)
    {
        $asset->update(['last_verified_at' => business_date()]);

        return $this->ok('Asset verified');
    }

    public function dispose(Request $r, FixedAsset $asset)
    {
        $d = $r->validate(['proceeds' => 'required|numeric|min:0', 'receipt_gl_id' => 'required|exists:gl_accounts,id', 'reason' => 'required|string']);
        if ($asset->status !== 'active') {
            throw new BusinessException('Asset is not active.');
        }
        $this->approvals()->submit('asset_disposal', "Dispose {$asset->tag_no} {$asset->name} for KES ".number_format($d['proceeds'], 2).": {$d['reason']}", ['asset_id' => $asset->id, 'proceeds' => $d['proceeds'], 'receipt_gl' => $d['receipt_gl_id']], (float) $d['proceeds'], $asset);

        return $this->ok('Disposal submitted for approval.');
    }

    public function depreciate(Request $r)
    {
        $date = $r->validate(['date' => 'nullable|date'])['date'] ?? business_date()->copy()->endOfMonth()->toDateString();
        $total = $this->svc->depreciate(\Illuminate\Support\Carbon::parse($date));

        return $this->ok('Depreciation posted: KES '.number_format($total, 2));
    }
}
