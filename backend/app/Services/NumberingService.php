<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\NumberSequence;
use Illuminate\Support\Facades\DB;

/** Number formats defined in Setup (member, account, loan, receipt, journal ...). */
class NumberingService
{
    public function next(string $key, ?int $branchId = null): string
    {
        return DB::transaction(function () use ($key, $branchId) {
            $seq = NumberSequence::where('key', $key)->lockForUpdate()->first()
                ?? NumberSequence::create(['key' => $key, 'prefix' => strtoupper(substr($key, 0, 3)), 'padding' => 6]);
            $n = $seq->next_number;
            $seq->next_number = $n + 1;
            $seq->saveQuietly();
            $branch = ($seq->include_branch && $branchId) ? (Branch::find($branchId)?->code ?? '') : '';

            return $seq->prefix.$branch.str_pad((string) $n, $seq->padding, '0', STR_PAD_LEFT);
        });
    }

    /** Account number: branch + product code + sequence + Luhn check digit. */
    public function accountNumber(string $productCode, ?int $branchId): string
    {
        $branch = $branchId ? (Branch::find($branchId)?->code ?? '00') : '00';
        $seq = $this->next('account');
        $digits = preg_replace('/\D/', '', $seq);
        $base = $branch.strtoupper($productCode).$digits;

        return $base.$this->luhn(preg_replace('/\D/', '', $base) ?: $digits);
    }

    protected function luhn(string $num): int
    {
        $sum = 0;
        $alt = true;
        for ($i = strlen($num) - 1; $i >= 0; $i--) {
            $n = (int) $num[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return (10 - ($sum % 10)) % 10;
    }
}
