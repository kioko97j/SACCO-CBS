<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChannelSession;
use App\Models\ChannelUser;
use Illuminate\Http\Request;

/** Module 14 Operations (staff side): manage member app / portal / USSD access. */
class ChannelController extends Controller
{
    public function index(Request $r)
    {
        $q = ChannelUser::with('member:id,member_no,first_name,last_name')->orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->paginate($q, $r, ['phone']);
    }

    public function setStatus(Request $r, ChannelUser $user)
    {
        $d = $r->validate(['status' => 'required|in:active,blocked,pending', 'reason' => 'required|string']);
        $user->update(['status' => $d['status'], 'failed_attempts' => 0]);
        if ($d['status'] !== 'active') {
            $user->tokens()->delete();
        }
        $user->writeAudit('status_change', null, ['status' => $d['status']], $d['reason']);

        return $this->ok('Channel access updated');
    }

    /** PIN reset: member re-activates with an OTP sent to the registered phone. */
    public function resetPin(ChannelUser $user)
    {
        $user->update(['pin_hash' => null, 'status' => 'pending', 'failed_attempts' => 0, 'device_id' => null]);
        $user->tokens()->delete();

        return $this->ok('PIN reset. The member must re-activate from the app, portal or USSD.');
    }

    public function sessions(Request $r)
    {
        return $this->paginate(ChannelSession::orderByDesc('id'), $r, ['session_id', 'phone']);
    }
}
