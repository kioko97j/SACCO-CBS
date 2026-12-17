<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/** Staff API guard: active account, validity window, forced password change, idle timeout. */
class StaffSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['message' => 'Staff login required.'], 401);
        }
        if (! $user->is_active || ($user->valid_to && $user->valid_to->isPast())) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => 'Your account is inactive or expired.'], 401);
        }
        $token = $user->currentAccessToken();
        $idle = (int) setting('security.session_timeout_minutes', 15);
        if ($token && $idle > 0 && isset($token->id)) {
            $key = "cbs.seen.{$token->id}";
            $seen = Cache::get($key);
            if ($seen && $seen < now()->subMinutes($idle)->getTimestamp()) {
                $token->delete();
                Cache::forget($key);

                return response()->json(['message' => 'Session expired due to inactivity. Please log in again.'], 401);
            }
            Cache::put($key, now()->getTimestamp(), now()->addDay());
        }
        $passwordRoutes = ['api/auth/change-password', 'api/auth/me', 'api/auth/logout'];
        if ($user->must_change_password && ! in_array($request->path(), $passwordRoutes, true)) {
            return response()->json(['message' => 'You must change your password before continuing.', 'must_change_password' => true], 423);
        }

        return $next($request);
    }
}
