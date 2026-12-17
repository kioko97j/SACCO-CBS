<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** Safaricom callbacks are accepted only from whitelisted IPs (setting mpesa.callback_ips, comma separated). Empty list or simulation mode = allow. */
class MpesaIpWhitelist
{
    public function handle(Request $request, Closure $next): Response
    {
        $ips = array_filter(array_map('trim', explode(',', (string) setting('mpesa.callback_ips', ''))));
        if ($ips && ! setting('mpesa.simulation_mode', true) && ! in_array($request->ip(), $ips, true)) {
            Log::warning('M-Pesa callback rejected from '.$request->ip());

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 403);
        }

        return $next($request);
    }
}
