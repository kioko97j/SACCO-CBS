<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard: perm:members.members.view,members.members.edit (any one of the codes grants access).
 * A code without an action (module.screen) means module.screen.view.
 */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$codes): Response
    {
        $user = $request->user();
        if (! $user || ! ($user instanceof \App\Models\User)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $codes = array_map(fn ($c) => substr_count($c, '.') === 1 ? "{$c}.view" : $c, $codes);
        if (! $user->hasPermission(...$codes)) {
            return response()->json(['message' => 'You do not have permission for this action ('.implode(' or ', $codes).'). Contact the System Administrator.'], 403);
        }

        return $next($request);
    }
}
