<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\EodRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SodRule;
use App\Models\User;
use App\Services\EodService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Module 1 Setup (users, roles, permission matrix) and Operations (approvals, EOD, audit). */
class AdminController extends Controller
{
    // ------------------------------------------------------------- Users

    public function users(Request $r)
    {
        return $this->paginate(User::with('roles:id,name', 'branch:id,name')->orderBy('name'), $r, ['name', 'username', 'email', 'staff_no']);
    }

    public function showUser(User $user)
    {
        return response()->json($user->load('roles:id,name', 'branch:id,name')->toArray() + ['role_ids' => $user->roleIds()]);
    }

    public function storeUser(Request $r)
    {
        $d = $r->validate([
            'name' => 'required|string|max:120', 'username' => 'required|alpha_dash|unique:users,username', 'email' => 'required|email|unique:users,email',
            'staff_no' => 'nullable|string', 'phone' => 'nullable|string', 'branch_id' => 'nullable|exists:branches,id', 'member_id' => 'nullable|exists:members,id',
            'valid_from' => 'nullable|date', 'valid_to' => 'nullable|date', 'two_factor_enabled' => 'boolean',
            'role_ids' => 'array', 'role_ids.*' => 'exists:roles,id',
        ]);
        $this->assertSod($d['role_ids'] ?? []);
        $temp = 'Tmp#'.Str::random(6).random_int(10, 99);
        $user = DB::transaction(function () use ($d, $temp) {
            $u = User::create(collect($d)->except('role_ids')->all() + ['password' => $temp, 'is_active' => false, 'must_change_password' => true, 'password_changed_at' => now()]);
            $this->approvals()->submit('user_create', "Create user {$u->username} ({$u->name})", ['user_id' => $u->id, 'role_ids' => $d['role_ids'] ?? []], 0, $u);

            return $u;
        });

        return response()->json(['message' => 'User created and submitted for activation by a second administrator. Give the user the temporary password.', 'temporary_password' => $temp, 'user' => $user], 201);
    }

    public function updateUser(Request $r, User $user)
    {
        $d = $r->validate([
            'name' => 'sometimes|string|max:120', 'email' => ['sometimes', 'email', Rule::unique('users', 'email')->ignore($user->id)], 'staff_no' => 'nullable|string', 'phone' => 'nullable|string',
            'branch_id' => 'nullable|exists:branches,id', 'member_id' => 'nullable|exists:members,id', 'valid_from' => 'nullable|date', 'valid_to' => 'nullable|date',
            'two_factor_enabled' => 'boolean', 'is_active' => 'boolean', 'role_ids' => 'array', 'role_ids.*' => 'exists:roles,id',
        ]);
        if ($user->id === $this->user()->id && (isset($d['role_ids']) || isset($d['is_active']))) {
            throw new BusinessException('You cannot change your own roles or status.');
        }
        if (isset($d['role_ids'])) {
            $this->assertSod($d['role_ids']);
        }
        // Deactivation is immediate (security); everything else is maker-checker
        if (($d['is_active'] ?? null) === false) {
            $user->update(['is_active' => false]);
            $user->tokens()->delete();
            unset($d['is_active']);
        }
        if (! $d) {
            return $this->ok('User deactivated');
        }
        $req = $this->approvals()->submit('user_change', "Change user {$user->username}", ['user_id' => $user->id, 'changes' => $d], 0, $user);

        return response()->json(['message' => 'Changes submitted for approval.', 'approval_id' => $req->id], 202);
    }

    public function resetPassword(User $user)
    {
        $temp = 'Tmp#'.Str::random(6).random_int(10, 99);
        $user->forceFill(['password' => $temp, 'must_change_password' => true, 'failed_attempts' => 0, 'locked_until' => null])->save();
        $user->tokens()->delete();
        $user->writeAudit('password_reset', null, null, 'Password reset by '.$this->user()->username);

        return $this->ok('Password reset. Give the user the temporary password.', ['temporary_password' => $temp]);
    }

    public function unlock(User $user)
    {
        $user->forceFill(['failed_attempts' => 0, 'locked_until' => null])->save();

        return $this->ok('User unlocked');
    }

    protected function assertSod(array $roleIds): void
    {
        if (! $roleIds) {
            return;
        }
        $codes = Permission::whereIn('id', DB::table('permission_role')->whereIn('role_id', $roleIds)->pluck('permission_id'))->pluck('code')->all();
        foreach (SodRule::all() as $rule) {
            if (in_array($rule->permission_a, $codes) && in_array($rule->permission_b, $codes)) {
                throw new BusinessException("Segregation of duties conflict: {$rule->permission_a} and {$rule->permission_b} cannot be held by the same user. {$rule->description}");
            }
        }
    }

    // ------------------------------------------------------------- Roles & permission matrix

    public function roles()
    {
        return response()->json(Role::withCount('users', 'permissions')->orderBy('name')->get());
    }

    public function storeRole(Request $r)
    {
        $d = $r->validate(['code' => 'required|alpha_dash|unique:roles,code', 'name' => 'required|string', 'description' => 'nullable|string']);

        return response()->json(Role::create($d), 201);
    }

    public function updateRole(Request $r, Role $role)
    {
        $role->update($r->validate(['name' => 'required|string', 'description' => 'nullable|string']));

        return response()->json($role);
    }

    public function destroyRole(Role $role)
    {
        if ($role->is_system || $role->users()->exists()) {
            throw new BusinessException('System roles and roles assigned to users cannot be deleted.');
        }
        $role->delete();

        return $this->ok('Role deleted');
    }

    /** Matrix: modules -> setup/operations -> screens -> actions, with granted flags. */
    public function matrix(Role $role)
    {
        $granted = $role->permissions()->pluck('permissions.id')->all();
        $perms = Permission::orderBy('id')->get()->groupBy('module');
        $modules = [];
        foreach (config('cbs.modules') as $mk => $m) {
            $sections = [];
            foreach (['setup', 'operations'] as $part) {
                $screens = [];
                foreach ($m[$part] as $sk => [$label]) {
                    $screens[] = ['key' => $sk, 'label' => $label, 'actions' => ($perms[$mk] ?? collect())->where('screen', $sk)->map(fn ($p) => ['id' => $p->id, 'action' => $p->action, 'code' => $p->code, 'granted' => in_array($p->id, $granted)])->values()];
                }
                $sections[$part] = $screens;
            }
            $modules[] = ['key' => $mk, 'name' => $m['name'], 'no' => $m['no']] + $sections;
        }
        $pending = ApprovalRequest::where('type', 'role_permissions')->where('status', 'pending')->where('payload->role_id', $role->id)->exists();

        return response()->json(['role' => $role, 'modules' => $modules, 'actions' => config('cbs.actions'), 'pending_change' => $pending]);
    }

    public function saveMatrix(Request $r, Role $role)
    {
        $d = $r->validate(['permission_ids' => 'array', 'permission_ids.*' => 'integer|exists:permissions,id']);
        $ids = array_values(array_unique($d['permission_ids'] ?? []));
        $codes = Permission::whereIn('id', $ids)->pluck('code')->all();
        foreach (SodRule::all() as $rule) {
            if (in_array($rule->permission_a, $codes) && in_array($rule->permission_b, $codes)) {
                throw new BusinessException("Segregation of duties conflict in this role: {$rule->permission_a} with {$rule->permission_b}.");
            }
        }
        $current = $role->permissions()->pluck('permissions.id')->all();
        $added = count(array_diff($ids, $current));
        $removed = count(array_diff($current, $ids));
        $req = $this->approvals()->submit('role_permissions', "Role {$role->name}: +{$added} / -{$removed} permissions", ['role_id' => $role->id, 'permission_ids' => $ids], 0, $role);

        return response()->json(['message' => 'Permission changes submitted for approval by a second administrator.', 'approval_id' => $req->id], 202);
    }

    // ------------------------------------------------------------- Approval inbox

    public function approvalList(Request $r)
    {
        $u = $this->user();
        $svc = app(\App\Services\ApprovalService::class);
        $box = $r->query('box', 'inbox');
        $q = ApprovalRequest::with('maker:id,name,username')->orderByDesc('id');
        if ($box === 'inbox') {
            $items = $q->where('status', 'pending')->get()->filter(fn ($a) => $svc->canAct($a, $u))->values();

            return response()->json(['data' => $items, 'total' => $items->count()]);
        }
        if ($box === 'mine') {
            $q->where('maker_id', $u->id);
        } elseif ($box === 'pending') {
            $q->where('status', 'pending');
        }
        if ($r->filled('type')) {
            $q->where('type', $r->query('type'));
        }

        return $this->paginate($q, $r, ['title', 'type']);
    }

    public function showApproval(ApprovalRequest $approval)
    {
        $approval->load('maker:id,name,username', 'actions.user:id,name,username');
        $levels = collect($approval->levels ?? [])->map(fn ($id, $i) => ['level' => $i + 1, 'role' => Role::find($id)?->name ?? 'Any approver']);

        return response()->json($approval->toArray() + ['level_roles' => $levels, 'can_act' => app(\App\Services\ApprovalService::class)->canAct($approval, $this->user())]);
    }

    public function approve(Request $r, ApprovalRequest $approval)
    {
        $res = $this->approvals()->approve($approval, $this->user(), $r->input('comments'));

        return $this->ok($res->status === 'approved' ? 'Approved: '.($res->result ?? 'done') : 'Approved at this level; forwarded to the next approver.', ['approval' => $res]);
    }

    public function reject(Request $r, ApprovalRequest $approval)
    {
        $d = $r->validate(['comments' => 'required|string|min:3']);
        $this->approvals()->reject($approval, $this->user(), $d['comments']);

        return $this->ok('Rejected');
    }

    public function cancel(ApprovalRequest $approval)
    {
        $this->approvals()->cancel($approval, $this->user());

        return $this->ok('Cancelled');
    }

    // ------------------------------------------------------------- EOD and audit

    public function eodStatus(EodService $eod)
    {
        return response()->json(['business_date' => business_date()->toDateString(), 'checks' => $eod->preChecks(),
            'runs' => EodRun::with('runner:id,name')->orderByDesc('id')->limit(30)->get()]);
    }

    public function eodRun(Request $r, EodService $eod)
    {
        $run = $eod->run($this->user()->id, (bool) $r->boolean('force'));

        return $this->ok("End of day completed. New business date ".business_date()->toDateString(), ["run" => $run]);
    }

    public function audit(Request $r)
    {
        $q = AuditLog::with('user:id,name,username')->orderByDesc('id')
            ->when($r->query('user_id'), fn ($q, $v) => $q->where('user_id', $v))
            ->when($r->query('module'), fn ($q, $v) => $q->where('module', $v))
            ->when($r->query('event'), fn ($q, $v) => $q->where('event', $v))
            ->when($r->query('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($r->query('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v));

        return $this->paginate($q, $r, ['description', 'auditable_type', 'event'], 50);
    }
}
