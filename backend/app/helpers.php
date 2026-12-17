<?php

use App\Services\SettingsService;
use Illuminate\Support\Carbon;

if (! function_exists('setting')) {
    function setting(string $key, mixed $default = null): mixed
    {
        return app(SettingsService::class)->get($key, $default);
    }
}

if (! function_exists('business_date')) {
    /** The SACCO's current operating date, advanced by end-of-day (Module 1). */
    function business_date(): Carbon
    {
        return Carbon::parse(setting('institution.business_date', now()->toDateString()))->startOfDay();
    }
}

if (! function_exists('is_dt_sacco')) {
    /** FOSA features are active only for Deposit-Taking licence category. */
    function is_dt_sacco(): bool
    {
        return setting('institution.licence_category', 'DT') === 'DT';
    }
}

if (! function_exists('money')) {
    function money(float|int|string|null $v): float
    {
        return round((float) $v, 2);
    }
}

if (! function_exists('normalize_phone')) {
    /** Normalise Kenyan phone numbers to 2547XXXXXXXX / 2541XXXXXXXX. */
    function normalize_phone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $p = preg_replace('/\D/', '', $phone);
        if (str_starts_with($p, '0') && strlen($p) === 10) {
            $p = '254'.substr($p, 1);
        } elseif (strlen($p) === 9 && in_array($p[0], ['7', '1'])) {
            $p = '254'.$p;
        }

        return $p;
    }
}

if (! function_exists('money4')) {
    function money4(float|int|string|null $v): float
    {
        return round((float) $v, 4);
    }
}

if (! function_exists('staff_id')) {
    /** Logged-in staff user id, or null for member channels / system jobs (never a ChannelUser id). */
    function staff_id(): ?int
    {
        $u = auth()->user();

        return $u instanceof \App\Models\User ? $u->id : null;
    }
}
