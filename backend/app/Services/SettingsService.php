<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class SettingsService
{
    protected ?array $cache = null;

    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = Cache::rememberForever('cbs.settings', function () {
                return Setting::all()->mapWithKeys(fn ($s) => [$s->key => $this->cast($s->value, $s->type)])->all();
            });
        }

        return $this->cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) && $all[$key] !== null && $all[$key] !== '' ? $all[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $s = Setting::where('key', $key)->first();
        $stored = is_array($value) ? json_encode($value) : (is_bool($value) ? ($value ? '1' : '0') : $value);
        if ($s) {
            $s->update(['value' => $stored]);
        } else {
            Setting::create(['key' => $key, 'group' => explode('.', $key)[0], 'value' => $stored]);
        }
        $this->flush();
    }

    public function flush(): void
    {
        Cache::forget('cbs.settings');
        $this->cache = null;
    }

    public function group(string $group): array
    {
        return Setting::where('group', $group)->orderBy('id')->get()->map(fn ($s) => [
            'key' => $s->key, 'label' => $s->label, 'type' => $s->type, 'description' => $s->description,
            'value' => $this->cast($s->value, $s->type),
        ])->all();
    }

    protected function cast(?string $v, string $type): mixed
    {
        return match ($type) {
            'number', 'gl' => $v === null || $v === '' ? null : (float) $v + 0,
            'boolean' => in_array($v, ['1', 'true', 1, true], true),
            'json' => $v ? json_decode($v, true) : null,
            default => $v,
        };
    }
}
