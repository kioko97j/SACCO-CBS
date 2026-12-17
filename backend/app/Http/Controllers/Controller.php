<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ApprovalService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

abstract class Controller
{
    protected function user(): User
    {
        return request()->user();
    }

    /** Fine-grained check inside an action (any one code grants). */
    protected function authorizePerm(string ...$codes): void
    {
        if (! $this->user()->hasPermission(...$codes)) {
            throw new HttpException(403, 'You do not have permission for this action ('.implode(' or ', $codes).').');
        }
    }

    protected function approvals(): ApprovalService
    {
        return app(ApprovalService::class);
    }

    /** Standard list response: ?search=&per_page=&sort=&dir= */
    protected function paginate(Builder $q, Request $r, array $searchable = [], int $default = 25)
    {
        if (($s = trim((string) $r->query('search'))) !== '' && $searchable) {
            $q->where(function ($w) use ($s, $searchable) {
                foreach ($searchable as $col) {
                    $w->orWhere($col, 'like', "%{$s}%");
                }
            });
        }
        if ($sort = $r->query('sort')) {
            $q->reorder(preg_replace('/[^a-z0-9_.]/i', '', $sort), $r->query('dir') === 'asc' ? 'asc' : 'desc');
        }

        return $q->paginate(min(500, (int) $r->query('per_page', $default)));
    }

    protected function ok(string $message, array $extra = [])
    {
        return response()->json(['message' => $message] + $extra);
    }
}
