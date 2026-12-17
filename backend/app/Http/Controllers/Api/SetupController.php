<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\SettingsService;
use App\Services\SetupResourceService;
use Illuminate\Http\Request;

/**
 * Generic SETUP engine: every setup table in config/setup_resources.php and every
 * settings screen is served from here, guarded by {module}.{screen}.{action} permissions.
 * When security.setup_maker_checker is on, changes are queued for a second administrator.
 */
class SetupController extends Controller
{
    public function __construct(protected SetupResourceService $svc) {}

    protected function perm(string $resource, string $action): array
    {
        $def = $this->svc->def($resource);
        $this->authorizePerm("{$def['permission']}.{$action}");

        return $def;
    }

    public function schema(string $resource)
    {
        $this->perm($resource, 'view');
        $schema = $this->svc->schema($resource);
        $u = $this->user();
        $schema['can'] = collect(['create', 'edit', 'delete'])->mapWithKeys(fn ($a) => [$a => $u->hasPermission("{$schema['permission']}.{$a}")]);
        $schema['maker_checker'] = (bool) setting('security.setup_maker_checker', false);

        return response()->json($schema);
    }

    public function index(Request $r, string $resource)
    {
        $def = $this->perm($resource, 'view');
        $class = $def['model'];
        $q = $class::query()->with($def['with'] ?? []);
        [$col, $dir] = $def['order'] ?? ['id', 'asc'];
        $q->orderBy($col, $dir);
        if (($f = $def['filter'] ?? null) && $r->filled($f)) {
            $q->where($f, $r->query($f));
        }
        $searchable = array_values(array_filter($def['columns'], fn ($c) => ! str_ends_with($c, '_id') && ! str_starts_with($c, 'is_')));

        return $this->paginate($q, $r, $searchable, $def['per_page'] ?? 50);
    }

    public function show(string $resource, int $id)
    {
        $def = $this->perm($resource, 'view');
        $m = $def['model']::with($def['with'] ?? [])->findOrFail($id);
        $data = $m->toArray();
        foreach ($def['fields'] as $f) {
            if ($f['type'] === 'secret') {
                // Secrets are never returned: only which keys have a value
                $data[$f['name']] = collect($f['keys'] ?? [])->mapWithKeys(fn ($k) => [$k => ! empty(($m->{$f['name']} ?? [])[$k]) ? '********' : ''])->all();
            }
            if ($f['type'] === 'rows' && ! empty($f['relation'])) {
                $data[$f['name']] = $m->{$f['relation']}()->get()->toArray();
            }
        }

        return response()->json($data);
    }

    public function store(Request $r, string $resource)
    {
        $this->perm($resource, 'create');
        $data = $this->svc->validate($resource, $r->all());

        return $this->change($resource, 'create', null, $data);
    }

    public function update(Request $r, string $resource, int $id)
    {
        $this->perm($resource, 'edit');
        $data = $this->svc->validate($resource, $r->all(), $id);

        return $this->change($resource, 'update', $id, $data);
    }

    public function destroy(string $resource, int $id)
    {
        $this->perm($resource, 'delete');

        return $this->change($resource, 'delete', $id, []);
    }

    protected function change(string $resource, string $op, ?int $id, array $data)
    {
        $def = $this->svc->def($resource);
        if (setting('security.setup_maker_checker', false)) {
            $safe = $data;
            foreach ($def['fields'] as $f) {
                if ($f['type'] === 'secret' && isset($safe[$f['name']])) {
                    // secrets travel encrypted inside the pending payload
                    $safe[$f['name']] = array_map(fn ($v) => $v === '' || $v === null ? $v : encrypt($v), (array) $safe[$f['name']]);
                    $safe['__encrypted'][] = $f['name'];
                }
            }
            $req = $this->approvals()->submit('setup_change', ucfirst($op)." {$def['title']}".($id ? " #{$id}" : ''), ['resource' => $resource, 'op' => $op, 'id' => $id, 'data' => $safe]);

            return response()->json(['message' => 'Change submitted for approval (maker-checker).', 'approval_id' => $req->id, 'pending' => true], 202);
        }
        $m = $this->svc->apply($resource, $op, $id, $data);

        return response()->json(['message' => ucfirst($op).'d successfully', 'data' => $m]);
    }

    public function options(string $source)
    {
        return response()->json($this->svc->options($source));
    }

    // ------------------------------------------------------------- Settings screens

    protected function screenGroups(string $screen, string $action): array
    {
        $groups = config("setup_resources.settings_screens")[$screen] ?? throw new BusinessException('Unknown settings screen.');
        $this->authorizePerm("{$screen}.{$action}");

        return $groups;
    }

    public function settings(string $screen)
    {
        $groups = $this->screenGroups($screen, 'view');
        $rows = Setting::whereIn('group', $groups)->orderBy('group')->orderBy('id')->get()->map(fn ($s) => [
            'key' => $s->key, 'group' => $s->group, 'label' => $s->label ?? $s->key, 'type' => $s->type, 'description' => $s->description,
            'options' => $s->options ?? null, 'value' => app(SettingsService::class)->get($s->key),
        ]);

        return response()->json(['screen' => $screen, 'groups' => $groups, 'settings' => $rows,
            'can_edit' => $this->user()->hasPermission("{$screen}.edit"), 'maker_checker' => (bool) setting('security.setup_maker_checker', false)]);
    }

    public function saveSettings(Request $r, string $screen)
    {
        $groups = $this->screenGroups($screen, 'edit');
        $values = (array) $r->input('values', []);
        $allowed = Setting::whereIn('group', $groups)->pluck('key')->all();
        $values = array_intersect_key($values, array_flip($allowed));
        if (! $values) {
            throw new BusinessException('Nothing to save.');
        }
        if (setting('security.setup_maker_checker', false)) {
            $req = $this->approvals()->submit('settings_change', 'Update settings: '.implode(', ', array_keys($values)), ['values' => $values]);

            return response()->json(['message' => 'Settings submitted for approval.', 'approval_id' => $req->id, 'pending' => true], 202);
        }
        $s = app(SettingsService::class);
        foreach ($values as $k => $v) {
            $s->set($k, $v);
        }

        return $this->ok(count($values).' settings saved');
    }
}
