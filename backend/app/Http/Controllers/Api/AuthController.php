<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Staff authentication with lockout, password policy, password expiry and optional SMS OTP (Module 1). */
class AuthController extends Controller
{
    public function login(Request $r)
    {
        $d = $r->validate(['username' => 'required|string', 'password' => 'required|string']);
        $u = User::where('username', $d['username'])->orWhere('email', $d['username'])->first();
        $generic = 'Invalid username or password.';
        if (! $u) {
            throw new BusinessException($generic);
        }
        if ($u->locked_until && $u->locked_until->isFuture()) {
            throw new BusinessException('Account locked after repeated failed attempts. Try again after '.$u->locked_until->format('H:i').' or contact the System Administrator.');
        }
        if (! Hash::check($d['password'], $u->password)) {
            $max = (int) setting('security.max_failed_attempts', 5);
            $attempts = $u->failed_attempts + 1;
            $u->forceFill(['failed_attempts' => $attempts, 'locked_until' => $attempts >= $max ? now()->addMinutes((int) setting('security.lockout_minutes', 30)) : null])->saveQuietly();
            $u->writeAudit('login_failed', null, ['ip' => $r->ip()], 'Failed login attempt '.$attempts);
            throw new BusinessException($attempts >= $max ? 'Account locked after repeated failed attempts.' : $generic);
        }
        if (! $u->is_active) {
            throw new BusinessException('Your account is not active. Contact the System Administrator.');
        }
        if (($u->valid_from && $u->valid_from->isFuture()) || ($u->valid_to && $u->valid_to->endOfDay()->isPast())) {
            throw new BusinessException('Your account is outside its validity period.');
        }
        $u->forceFill(['failed_attempts' => 0, 'locked_until' => null])->saveQuietly();

        if ($u->two_factor_enabled || setting('security.two_factor_required', false)) {
            $code = (string) random_int(100000, 999999);
            $u->forceFill(['two_factor_code' => Hash::make($code), 'two_factor_expires_at' => now()->addMinutes(5)])->saveQuietly();
            if ($u->phone) {
                app(SmsService::class)->send($u->phone, "Your SACCO CBS login code is {$code}. It expires in 5 minutes.", 'staff_otp', null, true);
            }

            return response()->json(['otp_required' => true, 'username' => $u->username, 'message' => 'A one-time code has been sent to your registered phone.']
                + (app()->isLocal() && setting('mpesa.simulation_mode', true) ? ['dev_code' => $code] : []));
        }

        return $this->issue($u, $r);
    }

    public function verifyOtp(Request $r)
    {
        $d = $r->validate(['username' => 'required', 'password' => 'required', 'code' => 'required']);
        $u = User::where('username', $d['username'])->firstOrFail();
        if (! Hash::check($d['password'], $u->password) || ! $u->two_factor_code || $u->two_factor_expires_at?->isPast() || ! Hash::check($d['code'], $u->two_factor_code)) {
            throw new BusinessException('Invalid or expired code.');
        }
        $u->forceFill(['two_factor_code' => null, 'two_factor_expires_at' => null])->saveQuietly();

        return $this->issue($u, $r);
    }

    protected function issue(User $u, Request $r)
    {
        $days = (int) setting('security.password_expiry_days', 90);
        if ($days > 0 && $u->password_changed_at && $u->password_changed_at->lt(now()->subDays($days))) {
            $u->must_change_password = true;
        }
        if (! setting('security.allow_concurrent_sessions', false)) {
            $u->tokens()->delete();
        }
        $u->forceFill(['last_login_at' => now(), 'last_login_ip' => $r->ip()])->saveQuietly();
        $u->writeAudit('login', null, ['ip' => $r->ip()], 'Logged in');
        $token = $u->createToken('staff', ['staff'])->plainTextToken;

        return response()->json(['token' => $token, 'user' => $this->profile($u)]);
    }

    public function me(Request $r)
    {
        return response()->json(['user' => $this->profile($r->user())]);
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return $this->ok('Logged out');
    }

    /** Unlock a locked workstation screen: re-enter the password (the session stays signed in). */
    public function unlock(Request $r)
    {
        $u = $r->user();
        if (! Hash::check($r->validate(['password' => 'required|string'])['password'], $u->password)) {
            $u->writeAudit('unlock_failed', null, null, 'Wrong password at the lock screen');
            throw new BusinessException('Incorrect password.');
        }

        return $this->ok('Unlocked');
    }

    public function changePassword(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['current_password' => 'required', 'password' => 'required|confirmed']);
        if (! Hash::check($d['current_password'], $u->password)) {
            throw new BusinessException('Current password is incorrect.');
        }
        self::assertPasswordPolicy($d['password'], $u);
        $history = array_slice(array_merge([$u->password], $u->password_history ?? []), 0, (int) setting('security.password_history', 5));
        $u->forceFill(['password' => $d['password'], 'password_history' => $history, 'password_changed_at' => now(), 'must_change_password' => false])->save();

        return $this->ok('Password changed');
    }

    public static function assertPasswordPolicy(string $pw, ?User $u = null): void
    {
        $min = (int) setting('security.password_min_length', 8);
        if (strlen($pw) < $min) {
            throw new BusinessException("Password must be at least {$min} characters.");
        }
        if (setting('security.password_complexity', true) && ! (preg_match('/[A-Z]/', $pw) && preg_match('/[a-z]/', $pw) && preg_match('/\d/', $pw) && preg_match('/[^A-Za-z0-9]/', $pw))) {
            throw new BusinessException('Password must contain upper and lower case letters, a number and a symbol.');
        }
        if ($u) {
            foreach (array_merge([$u->password], $u->password_history ?? []) as $old) {
                if ($old && Hash::check($pw, $old)) {
                    throw new BusinessException('You cannot reuse a recent password.');
                }
            }
        }
    }

    public function profile(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'email' => $u->email, 'staff_no' => $u->staff_no,
            'branch' => $u->branch?->only(['id', 'code', 'name']), 'is_system_admin' => $u->is_system_admin,
            'must_change_password' => (bool) $u->must_change_password, 'roles' => $u->roles()->pluck('name'),
            'permissions' => $u->permissionCodes(),
            'institution' => ['name' => setting('institution.name', 'SACCO'), 'short_name' => setting('institution.short_name', 'SACCO'),
                'licence_category' => setting('institution.licence_category', 'DT'), 'business_date' => business_date()->toDateString(),
                'mpesa_simulation' => (bool) setting('mpesa.simulation_mode', true)],
            'menu' => MenuController::build($u),
        ];
    }
}
