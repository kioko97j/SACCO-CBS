<?php

namespace App\Services;

use App\Models\Charge;

/** Central charges engine (Module 16): products reference charge codes defined once here. */
class ChargeService
{
    /** @return array{charge: ?Charge, fee: float, excise: float, total: float} */
    public function compute(?string $code, float $amount): array
    {
        $charge = $code ? Charge::where('code', $code)->where('is_active', true)->first() : null;
        if (! $charge) {
            return ['charge' => null, 'fee' => 0.0, 'excise' => 0.0, 'total' => 0.0];
        }
        $fee = match ($charge->calculation) {
            'percentage' => $amount * (float) $charge->percentage / 100,
            'tiered' => $this->tier($charge->tiers ?? [], $amount),
            default => (float) $charge->amount,
        };
        if ($fee === null) {
            return ['charge' => $charge, 'fee' => 0.0, 'excise' => 0.0, 'total' => 0.0, 'blocked' => true];
        }
        if ($charge->min_amount !== null) {
            $fee = max($fee, (float) $charge->min_amount);
        }
        if ($charge->max_amount !== null && (float) $charge->max_amount > 0) {
            $fee = min($fee, (float) $charge->max_amount);
        }
        $fee = money($fee);
        $excise = $charge->excise_applicable ? money($fee * (float) setting('tax.excise_rate', 20) / 100) : 0.0;

        return ['charge' => $charge, 'fee' => $fee, 'excise' => $excise, 'total' => money($fee + $excise)];
    }

    /** Tier rows: [{min, max, amount, percentage, blocked}] ; returns null when the band is "Not allowed". */
    protected function tier(array $tiers, float $amount): ?float
    {
        foreach ($tiers as $t) {
            $min = (float) ($t['min'] ?? 0);
            $max = isset($t['max']) && $t['max'] !== '' && $t['max'] !== null ? (float) $t['max'] : INF;
            if ($amount >= $min && $amount <= $max) {
                if (! empty($t['blocked'])) {
                    return null;
                }

                return (float) ($t['amount'] ?? 0) + $amount * (float) ($t['percentage'] ?? 0) / 100;
            }
        }

        return 0.0;
    }

    /** Credit-side journal lines for a computed charge (fee income + excise duty payable). */
    public function creditLines(array $computed, ?int $memberId = null): array
    {
        if (($computed['total'] ?? 0) <= 0) {
            return [];
        }
        $lines = [['gl' => $computed['charge']->income_gl_id, 'credit' => $computed['fee'], 'member_id' => $memberId, 'narration' => $computed['charge']->name]];
        if ($computed['excise'] > 0) {
            $lines[] = ['gl' => '@excise_payable', 'credit' => $computed['excise'], 'member_id' => $memberId, 'narration' => 'Excise duty on '.$computed['charge']->name];
        }

        return $lines;
    }
}
