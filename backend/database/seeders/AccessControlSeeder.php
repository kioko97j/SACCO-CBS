<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SodRule;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** Permissions generated from config/cbs.php, default roles (spec 3.2), SoD rules and initial users. */
class AccessControlSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('cbs.modules') as $mk => $m) {
            foreach (['setup', 'operations'] as $section) {
                foreach ($m[$section] as $sk => [$label, $actions]) {
                    foreach ($actions as $a) {
                        Permission::updateOrCreate(['code' => "{$mk}.{$sk}.{$a}"], [
                            'module' => $mk, 'section' => $section, 'screen' => $sk, 'action' => $a,
                            'description' => "{$m['name']} / ".ucfirst($section)." / {$label}: ".ucfirst($a),
                        ]);
                    }
                }
            }
        }

        $all = Permission::pluck('code', 'id');
        foreach (config('cbs.default_roles') as $code => [$name, $patterns]) {
            $role = Role::updateOrCreate(['code' => $code], ['name' => $name, 'is_system' => true]);
            $ids = $all->filter(fn ($c) => collect($patterns)->contains(fn ($p) => Str::is($p, $c)))->keys();
            $role->permissions()->sync($ids);
        }

        // Segregation of duties: a user may not both create and approve the same item types
        foreach ([
            ['gl.journals.create', 'gl.journals.approve', 'Journal maker cannot be the journal approver.'],
            ['teller.teller.create', 'gl.journals.create', 'Tellers cannot pass manual journals.'],
            ['mpesa.suspense.create', 'mpesa.suspense.approve', 'Suspense allocation maker cannot approve allocations.'],
        ] as [$a, $b, $desc]) {
            SodRule::updateOrCreate(['permission_a' => $a, 'permission_b' => $b], ['description' => $desc]);
        }

        $hq = Branch::where('code', '01')->first();
        $roles = Role::pluck('id', 'code');
        $users = [
            ['admin', 'System Administrator', true, ['SYSADMIN']],
            ['admin2', 'Second Administrator (checker)', true, ['SYSADMIN']],
            ['ceo', 'Jane Wanjiku (CEO)', false, ['CEO']],
            ['finance', 'Peter Otieno (Accountant)', false, ['FINANCE']],
            ['credit', 'Mary Achieng (Credit Officer)', false, ['CREDIT_OFFICER']],
            ['creditmgr', 'David Kiptoo (Credit Manager)', false, ['CREDIT_MANAGER']],
            ['teller', 'Grace Muthoni (Teller)', false, ['TELLER']],
            ['supervisor', 'John Kamau (Senior Teller)', false, ['SENIOR_TELLER']],
            ['service', 'Lucy Njeri (Customer Service)', false, ['CUSTOMER_SERVICE']],
            ['recovery', 'Samuel Mutua (Recovery)', false, ['RECOVERY_OFFICER']],
            ['auditor', 'Ann Chebet (Internal Audit)', false, ['AUDITOR']],
            ['committee', 'Joseph Mwangi (Credit Committee)', false, ['CREDIT_COMMITTEE']],
            ['board', 'Esther Wambui (Board Chair)', false, ['BOARD']],
            ['hr', 'Rose Akinyi (HR Manager)', false, ['HR_MANAGER']],
            ['registry', 'Paul Kioko (Registry Clerk)', false, ['REGISTRY']],
        ];
        foreach ($users as $i => [$username, $name, $sysadmin, $roleCodes]) {
            $u = User::updateOrCreate(['username' => $username], [
                'name' => $name, 'email' => "{$username}@sacco.local", 'password' => 'Password@123', 'staff_no' => sprintf('STF%03d', $i + 1),
                'phone' => '2547000000'.str_pad((string) ($i + 10), 2, '0', STR_PAD_LEFT), 'branch_id' => $hq?->id, 'is_active' => true, 'is_system_admin' => $sysadmin,
                'must_change_password' => false, 'password_changed_at' => now(),
            ]);
            $u->roles()->sync(collect($roleCodes)->map(fn ($c) => $roles[$c])->all());
        }
        // Internal maker for requests raised by member channels and automated jobs (cannot log in)
        User::updateOrCreate(['username' => 'system'], ['name' => 'System (channels & jobs)', 'email' => 'system@sacco.local', 'password' => Str::random(40),
            'is_active' => false, 'is_system_admin' => false, 'must_change_password' => false]);
    }
}
