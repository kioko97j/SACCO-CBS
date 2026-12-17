<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\AssetDepreciation;
use App\Models\FixedAsset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Module 18: Fixed assets. */
class AssetService
{
    public function __construct(protected PostingService $posting, protected NumberingService $numbers) {}

    public function acquire(array $d, int $paymentGl): FixedAsset
    {
        return DB::transaction(function () use ($d, $paymentGl) {
            $asset = FixedAsset::create(array_merge($d, ['tag_no' => $d['tag_no'] ?? $this->numbers->next('asset'), 'status' => 'active']));
            $cat = $asset->category;
            if ((float) $asset->cost < (float) $cat->capitalisation_threshold) {
                throw new BusinessException('Cost is below the capitalisation threshold of KES '.number_format($cat->capitalisation_threshold).'; expense it instead.');
            }
            $this->posting->post(['narration' => "Acquisition of {$asset->name} ({$asset->tag_no})", 'source' => 'system', 'type' => 'FA-ADD', 'lines' => [
                ['gl' => $cat->cost_gl_id, 'debit' => $asset->cost], ['gl' => $paymentGl, 'credit' => $asset->cost]]]);

            return $asset;
        });
    }

    public function monthlyCharge(FixedAsset $a): float
    {
        $cat = $a->category;
        if ($cat->is_land) {
            return 0;
        }
        $nbv = (float) $a->cost + (float) $a->revaluation_amount - (float) $a->accumulated_depreciation;
        $depreciable = max(0, $nbv - (float) $a->residual_value);
        $rate = (float) $cat->rate ?: ($cat->useful_life_years ? 100 / $cat->useful_life_years : 0);
        $charge = $cat->depreciation_method === 'reducing_balance' ? $nbv * $rate / 100 / 12 : ((float) $a->cost - (float) $a->residual_value) * $rate / 100 / 12;

        return money(min($charge, $depreciable));
    }

    public function depreciate(Carbon $date): float
    {
        $total = 0;
        foreach (FixedAsset::where('status', 'active')->where('acquisition_date', '<=', $date)->with('category')->get() as $a) {
            if ($a->last_depreciation_date && $a->last_depreciation_date->format('Ym') === $date->format('Ym')) {
                continue;
            }
            $amt = $this->monthlyCharge($a);
            if ($amt <= 0) {
                continue;
            }
            $j = $this->posting->post(['narration' => "Depreciation {$a->tag_no} {$date->format('M Y')}", 'source' => 'eod', 'type' => 'DEPRECIATION', 'lines' => [
                ['gl' => $a->category->depreciation_expense_gl_id, 'debit' => $amt], ['gl' => $a->category->accum_depreciation_gl_id, 'credit' => $amt]]]);
            AssetDepreciation::create(['fixed_asset_id' => $a->id, 'period_date' => $date, 'amount' => $amt, 'journal_id' => $j->id]);
            $a->update(['accumulated_depreciation' => money($a->accumulated_depreciation + $amt), 'last_depreciation_date' => $date]);
            $total += $amt;
        }

        return money($total);
    }

    public function dispose(FixedAsset $a, float $proceeds, int $receiptGl): void
    {
        DB::transaction(function () use ($a, $proceeds, $receiptGl) {
            $cat = $a->category;
            $nbv = (float) $a->cost - (float) $a->accumulated_depreciation;
            $gain = money($proceeds - $nbv);
            $lines = [
                ['gl' => $cat->accum_depreciation_gl_id, 'debit' => $a->accumulated_depreciation],
                ['gl' => $receiptGl, 'debit' => $proceeds],
                ['gl' => $cat->cost_gl_id, 'credit' => $a->cost],
            ];
            $lines[] = $gain >= 0 ? ['gl' => $cat->disposal_gl_id ?? '@asset_disposal', 'credit' => $gain] : ['gl' => $cat->disposal_gl_id ?? '@asset_disposal', 'debit' => -$gain];
            $this->posting->post(['narration' => "Disposal of {$a->tag_no} {$a->name}", 'source' => 'system', 'type' => 'FA-DISP', 'lines' => $lines]);
            $a->update(['status' => 'disposed', 'disposal_date' => business_date(), 'disposal_amount' => $proceeds]);
        });
    }
}
