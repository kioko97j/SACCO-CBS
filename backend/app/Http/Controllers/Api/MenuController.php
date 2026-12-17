<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;

/** Builds the module menu (Setup + Operations per module) filtered by the user's permissions. */
class MenuController extends Controller
{
    public static function build(User $u): array
    {
        $codes = $u->permissionCodes();
        $resources = collect(config('setup_resources.resources'))->mapWithKeys(fn ($d, $k) => [$d['permission'] => $k]);
        $settings = config('setup_resources.settings_screens');
        $fosa = is_dt_sacco();
        $menu = [];
        foreach (config('cbs.modules') as $mk => $m) {
            if (! empty($m['fosa']) && ! $fosa) {
                continue;
            }
            $entry = ['key' => $mk, 'no' => $m['no'], 'name' => $m['name'], 'icon' => $m['icon'], 'setup' => [], 'operations' => []];
            foreach (['setup', 'operations'] as $part) {
                foreach ($m[$part] as $sk => [$label, $actions]) {
                    $prefix = "{$mk}.{$sk}.";
                    $mine = array_values(array_filter($actions, fn ($a) => in_array($prefix.$a, $codes, true)));
                    if (! $mine) {
                        continue;
                    }
                    $code = "{$mk}.{$sk}";
                    $kind = isset($settings[$code]) ? 'settings' : ($resources->has($code) ? 'resource' : 'custom');
                    $entry[$part][] = ['key' => $sk, 'label' => $label, 'code' => $code, 'actions' => $mine, 'kind' => $kind,
                        'resource' => $resources[$code] ?? null, 'path' => "/{$mk}/{$part}/{$sk}"];
                }
            }
            if ($entry['setup'] || $entry['operations']) {
                $menu[] = $entry;
            }
        }

        return $menu;
    }

    public function index()
    {
        return response()->json(self::build($this->user()));
    }
}
