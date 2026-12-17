<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\NotificationLog;
use App\Models\SmsCampaign;
use App\Services\SmsService;
use Illuminate\Http\Request;

/** Module 17 Operations: message log, ad-hoc SMS, bulk campaigns (approved before sending). */
class NotificationController extends Controller
{
    public function log(Request $r)
    {
        $q = NotificationLog::orderByDesc('id')->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))->when($r->query('event'), fn ($q, $v) => $q->where('event', $v));

        return $this->paginate($q, $r, ['recipient', 'message', 'event']);
    }

    public function send(Request $r, SmsService $sms)
    {
        $d = $r->validate(['member_id' => 'nullable|exists:members,id', 'phone' => 'required_without:member_id|nullable|string', 'message' => 'required|string|max:480']);
        $m = isset($d['member_id']) ? Member::find($d['member_id']) : null;
        $log = $sms->send($m?->phone ?? $d['phone'], $d['message'], 'adhoc', $m?->id);

        return $this->ok("Message {$log->status}", ['log' => $log]);
    }

    public function resend(NotificationLog $log, SmsService $sms)
    {
        $sms->dispatch($log);

        return $this->ok("Message {$log->fresh()->status}");
    }

    public function campaigns()
    {
        return response()->json(SmsCampaign::orderByDesc('id')->get());
    }

    public function storeCampaign(Request $r)
    {
        $d = $r->validate(['name' => 'required|string', 'message' => 'required|string|max:480', 'segment' => 'nullable|array', 'segment.branch_id' => 'nullable|exists:branches,id',
            'segment.category_id' => 'nullable|exists:member_categories,id']);
        $count = Member::whereIn('status', ['active', 'dormant'])->where('marketing_consent', true)
            ->when($d['segment']['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))->when($d['segment']['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))->count();
        $c = SmsCampaign::create($d + ['status' => 'pending_approval', 'recipients' => $count, 'created_by' => $this->user()->id]);
        $this->approvals()->submit('sms_campaign', "SMS campaign '{$c->name}' to {$count} members", ['campaign_id' => $c->id], 0, $c);

        return response()->json(['message' => "Campaign to {$count} consenting members submitted for approval.", 'campaign' => $c], 201);
    }
}
