<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Member portal / app guard: token must belong to an active ChannelUser. */
class MemberChannel
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if (! $u instanceof \App\Models\ChannelUser || $u->status !== 'active') {
            return response()->json(['message' => 'Member login required.'], 401);
        }

        return $next($request);
    }
}
