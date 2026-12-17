<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MpesaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Public Daraja callbacks (no login; IP-whitelisted). Every callback is acknowledged quickly;
 * processing errors are logged and the raw payload is kept so nothing is lost.
 */
class MpesaCallbackController extends Controller
{
    public function __construct(protected MpesaService $svc) {}

    protected function safe(string $what, callable $fn)
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::error("M-Pesa {$what} callback failed: ".$e->getMessage(), ['payload' => request()->all()]);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function c2bValidation(Request $r)
    {
        try {
            return response()->json($this->svc->validateC2b($r->all()));
        } catch (\Throwable $e) {
            Log::error('M-Pesa validation error: '.$e->getMessage());

            return response()->json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']); // accept and park in suspense rather than lose the payment
        }
    }

    public function c2bConfirmation(Request $r)
    {
        return $this->safe('C2B confirmation', fn () => $this->svc->confirmC2b($r->all()));
    }

    public function stkCallback(Request $r)
    {
        return $this->safe('STK', fn () => $this->svc->stkCallback($r->all()));
    }

    public function b2cResult(Request $r)
    {
        return $this->safe('B2C result', fn () => $this->svc->b2cResult($r->all()));
    }

    public function b2cTimeout(Request $r)
    {
        return $this->safe('B2C timeout', fn () => $this->svc->b2cTimeout($r->all()));
    }

    public function balanceResult(Request $r)
    {
        return $this->safe('balance', fn () => $this->svc->balanceResult($r->all()));
    }

    public function genericResult(Request $r, string $kind)
    {
        Log::info("M-Pesa {$kind} result", $r->all());

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
