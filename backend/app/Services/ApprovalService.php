<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\ApprovalAction;
use App\Models\ApprovalRequest;
use App\Models\ApprovalWorkflow;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Maker-checker workflow engine (Module 1, section 4.4).
 *
 * For each transaction type the administrator defines approval levels by amount
 * band (and insider status). The maker can never approve their own item; each
 * level must be approved by a user holding the level's role.
 */
class ApprovalService
{
    public function submit(string $type, string $title, array $payload = [], float $amount = 0, ?Model $subject = null, bool $insider = false, ?User $maker = null): ApprovalRequest
    {
        // Member channels (portal/app/USSD) and callbacks submit as the internal 'system' user
        $maker ??= auth()->user() instanceof User ? auth()->user() : User::where('username', 'system')->first();
        if (! $maker) {
            throw new BusinessException('A logged-in maker is required for approval requests.');
        }
        $workflow = ApprovalWorkflow::with('levels')->where('type', $type)->where('is_active', true)->first();
        $levels = $this->resolveLevels($workflow, $amount, $insider);

        $req = ApprovalRequest::create([
            'type' => $type,
            'title' => $title,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'payload' => $payload,
            'amount' => $amount,
            'is_insider' => $insider,
            'levels' => $levels,
            'current_level' => 1,
            'status' => 'pending',
            'maker_id' => $maker->id,
            'branch_id' => $maker->branch_id,
            'due_at' => now()->addHours($workflow->sla_hours ?? 24),
        ]);

        return $req;
    }

    /** Ordered list of role ids for this request; empty = one level, any approver with inbox rights. */
    public function resolveLevels(?ApprovalWorkflow $wf, float $amount, bool $insider): array
    {
        if (! $wf) {
            return [];
        }
        $levels = $wf->levels;
        if ($insider && $levels->where('insider_only', true)->count()) {
            $levels = $levels->where('insider_only', true);
        } else {
            $levels = $levels->where('insider_only', false)->filter(fn ($l) => $amount >= (float) $l->min_amount && ($l->max_amount === null || $amount <= (float) $l->max_amount));
        }

        return $levels->sortBy('level')->pluck('role_id')->values()->all();
    }

    public function canAct(ApprovalRequest $r, User $u): bool
    {
        if ($r->status !== 'pending' || $r->maker_id === $u->id || ! $u->hasPermission('admin.approvals.approve')) {
            return false;
        }
        // Staff-as-member: cannot approve items about themselves
        if ($u->member_id && ($r->payload['member_id'] ?? null) == $u->member_id) {
            return false;
        }
        // Same user cannot approve two levels of the same request
        if ($r->actions()->where('user_id', $u->id)->exists()) {
            return false;
        }
        $levels = $r->levels ?? [];
        if (! $levels) {
            return true;
        }
        $roleId = $levels[$r->current_level - 1] ?? null;

        return in_array($roleId, $u->roleIds()) || ($u->is_system_admin && ! Role::whereKey($roleId)->exists());
    }

    public function approve(ApprovalRequest $r, User $u, ?string $comments = null): ApprovalRequest
    {
        return DB::transaction(function () use ($r, $u, $comments) {
            $r = ApprovalRequest::lockForUpdate()->find($r->id);
            if (! $this->canAct($r, $u)) {
                throw new BusinessException('You are not authorised to approve this item at its current level (maker cannot be checker).');
            }
            ApprovalAction::create(['approval_request_id' => $r->id, 'level' => $r->current_level, 'user_id' => $u->id, 'action' => 'approved', 'comments' => $comments]);
            $total = max(1, count($r->levels ?? []));
            if ($r->current_level < $total) {
                $r->update(['current_level' => $r->current_level + 1]);
                $r->writeAudit('approved_level', null, ['level' => $r->current_level - 1], "Level approved by {$u->name}");

                return $r;
            }
            $result = app(ApprovalHandlers::class)->approved($r, $u);
            $r->update(['status' => 'approved', 'completed_at' => now(), 'result' => is_string($result) ? $result : null]);
            $r->writeAudit('approved', null, ['type' => $r->type], "Final approval by {$u->name}");

            return $r;
        });
    }

    public function reject(ApprovalRequest $r, User $u, string $comments): ApprovalRequest
    {
        return DB::transaction(function () use ($r, $u, $comments) {
            if (! $this->canAct($r, $u)) {
                throw new BusinessException('You are not authorised to reject this item.');
            }
            ApprovalAction::create(['approval_request_id' => $r->id, 'level' => $r->current_level, 'user_id' => $u->id, 'action' => 'rejected', 'comments' => $comments]);
            app(ApprovalHandlers::class)->rejected($r, $u, $comments);
            $r->update(['status' => 'rejected', 'completed_at' => now(), 'result' => $comments]);
            $r->writeAudit('rejected', null, ['type' => $r->type], $comments);

            return $r;
        });
    }

    public function cancel(ApprovalRequest $r, User $u): void
    {
        if ($r->maker_id !== $u->id || $r->status !== 'pending') {
            throw new BusinessException('Only the maker can cancel a pending request.');
        }
        app(ApprovalHandlers::class)->rejected($r, $u, 'Cancelled by maker');
        $r->update(['status' => 'cancelled', 'completed_at' => now()]);
    }

    /** Whether a request type is waiting for a subject (prevents duplicates). */
    public function pendingFor(string $type, Model $subject): ?ApprovalRequest
    {
        return ApprovalRequest::where('type', $type)->where('subject_type', class_basename($subject))
            ->where('subject_id', $subject->getKey())->where('status', 'pending')->first();
    }
}
