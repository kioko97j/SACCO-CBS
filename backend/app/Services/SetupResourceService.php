<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Charge;
use App\Models\CostCentre;
use App\Models\GlAccount;
use App\Models\Lookup;
use App\Models\MemberCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Generic engine behind every SETUP table defined in config/setup_resources.php. */
class SetupResourceService
{
    public function def(string $key): array
    {
        $d = config("setup_resources.resources.{$key}");
        if (! $d) {
            throw new BusinessException("Unknown setup resource '{$key}'.");
        }

        return $d + ['key' => $key];
    }

    public function schema(string $key): array
    {
        $d = $this->def($key);

        return ['key' => $key, 'title' => $d['title'], 'permission' => $d['permission'], 'columns' => $d['columns'], 'fields' => $d['fields'],
            'sections' => $d['sections'] ?? null, 'filter' => $d['filter'] ?? null];
    }

    /** @return class-string<Model> */
    public function model(string $key): string
    {
        return $this->def($key)['model'];
    }

    public function validate(string $key, array $data, ?int $id = null): array
    {
        $d = $this->def($key);
        $model = new ($d['model']);
        $rules = [];
        foreach ($d['fields'] as $f) {
            $r = [! empty($f['required']) && $f['type'] !== 'secret' ? 'required' : 'nullable'];
            $r = array_merge($r, match ($f['type']) {
                'number', 'money', 'percent' => ['numeric'],
                'boolean' => ['boolean'],
                'date' => ['date'],
                'select' => [Rule::in($f['options'] ?? [])],
                'gl' => ['integer', Rule::exists('gl_accounts', 'id')],
                'member' => ['integer', Rule::exists('members', 'id')],
                'rows', 'tags', 'multiselect', 'secret' => ['array'],
                'json' => [fn ($a, $v, $fail) => is_array($v) || $v === null || json_decode((string) $v) !== null || $fail("{$f['label']} must be valid JSON.")],
                default => ['string', 'max:'.($f['type'] === 'textarea' ? 2000 : 255)],
            });
            if (! empty($f['unique'])) {
                $r[] = Rule::unique($model->getTable(), $f['name'])->ignore($id);
            }
            $rules[$f['name']] = $r;
        }
        $v = Validator::make($data, $rules);
        $v->validate();

        return $this->clean($key, $v->validated());
    }

    protected function clean(string $key, array $data): array
    {
        foreach ($this->def($key)['fields'] as $f) {
            if (! array_key_exists($f['name'], $data)) {
                continue;
            }
            $v = $data[$f['name']];
            if ($f['type'] === 'json' && is_string($v)) {
                $data[$f['name']] = $v === '' ? null : json_decode($v, true);
            }
            if ($f['type'] === 'boolean') {
                $data[$f['name']] = (bool) $v;
            }
            if (in_array($f['type'], ['number', 'money', 'percent', 'gl', 'ref', 'member']) && $v === '') {
                $data[$f['name']] = null;
            }
        }

        return $data;
    }

    /** Apply a create / update / delete (called directly or by the approval handler). */
    public function apply(string $key, string $op, ?int $id, array $data): ?Model
    {
        $d = $this->def($key);
        $class = $d['model'];

        return DB::transaction(function () use ($d, $class, $op, $id, $data) {
            if ($op === 'delete') {
                $m = $class::findOrFail($id);
                $m->delete();

                return null;
            }
            $relations = [];
            foreach ($d['fields'] as $f) {
                if ($f['type'] === 'rows' && ! empty($f['relation']) && array_key_exists($f['name'], $data)) {
                    $relations[$f['relation']] = $data[$f['name']] ?? [];
                    unset($data[$f['name']]);
                }
                if ($f['type'] === 'secret') {
                    $new = array_filter((array) ($data[$f['name']] ?? []), fn ($v) => $v !== null && $v !== '');
                    unset($data[$f['name']]);
                    if ($new) {
                        $old = $id ? ($class::find($id)?->{$f['name']} ?? []) : [];
                        $data[$f['name']] = array_merge((array) $old, $new);
                    }
                }
            }
            $m = $op === 'create' ? $class::create($data) : tap($class::findOrFail($id))->update($data);
            foreach ($relations as $rel => $rows) {
                $m->{$rel}()->delete();
                foreach ($rows as $row) {
                    $m->{$rel}()->create(array_filter($row, fn ($v) => $v !== '' && $v !== null));
                }
            }
            if ($d['key'] === 'gl_accounts' || str_contains($d['permission'], 'products')) {
                app(SettingsService::class)->flush();
            }

            return $m->fresh();
        });
    }

    /** Dropdown options for ref / gl / multiselect sources. */
    public function options(string $source): array
    {
        if (str_starts_with($source, 'lookup:')) {
            return Lookup::where('type', substr($source, 7))->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])->map(fn ($l) => ['id' => $l->id, 'code' => $l->code, 'name' => $l->name, 'label' => $l->name])->all();
        }

        return match ($source) {
            'gl' => GlAccount::where('is_header', false)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'type'])->map(fn ($g) => ['id' => $g->id, 'code' => $g->code, 'label' => "{$g->code} - {$g->name}", 'type' => $g->type])->all(),
            'branches' => Branch::orderBy('name')->get(['id', 'code', 'name'])->map(fn ($b) => ['id' => $b->id, 'label' => "{$b->code} - {$b->name}"])->all(),
            'users' => User::orderBy('name')->get(['id', 'name', 'username'])->map(fn ($u) => ['id' => $u->id, 'label' => "{$u->name} ({$u->username})"])->all(),
            'roles' => Role::orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['id' => $r->id, 'label' => $r->name])->all(),
            'permissions' => Permission::orderBy('code')->get(['id', 'code'])->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'label' => $p->code])->all(),
            'charges' => Charge::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'label' => "{$c->code} - {$c->name}"])->all(),
            'cost_centres' => CostCentre::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'label' => $c->name])->all(),
            'member_categories' => MemberCategory::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'label' => $c->name])->all(),
            'employers' => $this->named(\App\Models\Employer::class),
            'loan_products' => $this->named(\App\Models\LoanProduct::class, true),
            'savings_products' => $this->named(\App\Models\SavingsProduct::class, true),
            'fd_products' => $this->named(\App\Models\FdProduct::class, true),
            'bank_accounts' => \App\Models\BankAccount::orderBy('bank_name')->get()->map(fn ($b) => ['id' => $b->id, 'gl_account_id' => $b->gl_account_id, 'label' => "{$b->bank_name} {$b->account_no}"])->all(),
            'asset_categories' => $this->named(\App\Models\AssetCategory::class),
            'tills' => \App\Models\Till::with('user:id,name')->orderBy('code')->get()->map(fn ($t) => ['id' => $t->id, 'label' => $t->code.($t->user ? ' - '.$t->user->name : ''), 'status' => $t->status])->all(),
            'vaults' => \App\Models\Vault::orderBy('name')->get(['id', 'name'])->map(fn ($v) => ['id' => $v->id, 'label' => $v->name])->all(),
            'departments' => $this->named(\App\Models\Department::class, true),
            'designations' => $this->named(\App\Models\Designation::class, true),
            'salary_heads' => \App\Models\SalaryHead::where('is_active', true)->orderBy('sort')->get()->map(fn ($h) => ['id' => $h->id, 'code' => $h->code, 'label' => "{$h->name} ({$h->type})", 'type' => $h->type, 'category' => $h->category])->all(),
            'salary_groups' => $this->named(\App\Models\SalaryGroup::class, true),
            'employees' => \App\Models\Employee::orderBy('employee_no')->get()->map(fn ($e) => ['id' => $e->id, 'code' => $e->employee_no, 'label' => "{$e->employee_no} - {$e->full_name}", 'status' => $e->status])->all(),
            'salary_periods' => \App\Models\SalaryPeriod::orderByDesc('year')->orderByDesc('month')->get()->map(fn ($p) => ['id' => $p->id, 'label' => "{$p->label} ({$p->status})", 'status' => $p->status])->all(),
            'zones' => $this->named(\App\Models\Zone::class, true),
            'stations' => \App\Models\Station::with('zone:id,name')->where('is_active', true)->orderBy('name')->get()->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'label' => "{$s->code} - {$s->name}".($s->zone ? " ({$s->zone->name})" : ''), 'zone_id' => $s->zone_id])->all(),
            'credit_officers' => $this->named(\App\Models\CreditOfficer::class, true),
            'member_groups' => \App\Models\MemberGroup::orderBy('name')->get()->map(fn ($g) => ['id' => $g->id, 'code' => $g->group_no, 'label' => "{$g->group_no} - {$g->name}"])->all(),
            'suppliers' => $this->named(\App\Models\Supplier::class, true),
            'inventory_categories' => $this->named(\App\Models\InventoryCategory::class, true),
            'package_types' => $this->named(\App\Models\PackageType::class),
            'units_of_measure' => $this->named(\App\Models\UnitOfMeasure::class),
            'inventory_items' => \App\Models\InventoryItem::where('is_active', true)->orderBy('name')->get()->map(fn ($i) => ['id' => $i->id, 'code' => $i->code, 'label' => "{$i->code} - {$i->name} (on hand {$i->quantity_on_hand})", 'average_cost' => $i->average_cost])->all(),
            'cheque_types' => $this->named(\App\Models\ChequeType::class, true),
            'unpay_reasons' => $this->named(\App\Models\UnpayReason::class, true),
            'insurers' => $this->named(\App\Models\Insurer::class, true),
            'mpesa_shortcodes' => \App\Models\MpesaShortcode::orderBy('shortcode')->get(['id', 'name', 'shortcode', 'type'])->map(fn ($m) => ['id' => $m->id, 'code' => $m->shortcode, 'label' => "{$m->shortcode} - {$m->name} ({$m->type})"])->all(),
            default => [],
        };
    }

    /** id/code/label options for a model with name (and optionally code / is_active). */
    protected function named(string $model, bool $active = false): array
    {
        return $model::query()->when($active, fn ($q) => $q->where('is_active', true))->orderBy('name')->get()
            ->map(fn ($m) => ['id' => $m->id, 'code' => $m->code ?? null, 'label' => (($m->code ?? null) ? "{$m->code} - " : '').$m->name])->all();
    }
}
