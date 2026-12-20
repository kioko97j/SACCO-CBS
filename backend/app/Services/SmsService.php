<?php

namespace App\Services;

use App\Models\IntegrationCredential;
use App\Models\Member;
use App\Models\NotificationLog;
use App\Models\SmsTemplate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Module 17: SMS & notifications. Templates per event with {Placeholders}.
 * Drivers: "log" (development), "africastalking", "generic" (HTTP JSON POST).
 */
class SmsService
{
    public function notify(Member|string|null $to, string $event, array $data = []): ?NotificationLog
    {
        if (! $to) {
            return null;
        }
        $tpl = SmsTemplate::where('event', $event)->where('channel', 'sms')->where('is_active', true)->first();
        if (! $tpl) {
            return null;
        }
        $member = $to instanceof Member ? $to : null;
        $data = array_merge([
            'Name' => $member ? ($member->first_name ?: $member->full_name) : '',
            'MemberNo' => $member?->member_no,
            'FosaAccount' => $member?->account('savings')?->account_no ?? 'your FOSA account number',
            'Sacco' => setting('institution.short_name', setting('institution.name')),
            'Paybill' => setting('mpesa.paybill_display'),
            'Date' => business_date()->format('d/m/Y'),
        ], $data);
        $msg = preg_replace_callback('/\{(\w+)\}/', fn ($m) => isset($data[$m[1]]) ? (is_numeric($data[$m[1]]) && ! in_array($m[1], ['MemberNo', 'FosaAccount', 'LoanNo', 'Ref', 'Paybill', 'Pin', 'Otp']) ? number_format((float) $data[$m[1]], 2) : $data[$m[1]]) : $m[0], $tpl->body);

        return $this->send($member ? $member->phone : $to, $msg, $event, $member?->id, $tpl->is_transactional);
    }

    public function send(string $phone, string $message, ?string $event = null, ?int $memberId = null, bool $transactional = true, ?int $campaignId = null): NotificationLog
    {
        $log = NotificationLog::create([
            'channel' => 'sms', 'event' => $event, 'member_id' => $memberId, 'recipient' => normalize_phone($phone) ?? $phone,
            'message' => $message, 'status' => 'queued', 'campaign_id' => $campaignId,
        ]);
        $this->dispatch($log);

        return $log;
    }

    public function dispatch(NotificationLog $log): void
    {
        $cred = IntegrationCredential::where('service', 'sms')->where('is_active', true)->first();
        $driver = $cred?->config['driver'] ?? 'log';
        $log->attempts++;
        try {
            if (! setting('notifications.sms_enabled', true) || $driver === 'log') {
                Log::channel('single')->info("[SMS to {$log->recipient}] {$log->message}");
                $log->status = 'sent';
                $log->provider_response = 'logged (driver=log)';
            } elseif ($driver === 'africastalking') {
                $res = Http::asForm()->withHeaders(['apiKey' => $cred->secrets['api_key'] ?? '', 'Accept' => 'application/json'])
                    ->post($cred->environment === 'production' ? 'https://api.africastalking.com/version1/messaging' : 'https://api.sandbox.africastalking.com/version1/messaging', [
                        'username' => $cred->config['username'] ?? 'sandbox', 'to' => '+'.$log->recipient,
                        'message' => $log->message, 'from' => $cred->config['sender_id'] ?? null,
                    ]);
                $log->status = $res->successful() ? 'sent' : 'failed';
                $log->provider_response = substr($res->body(), 0, 1000);
            } else {
                $res = Http::withToken($cred->secrets['api_key'] ?? '')->post($cred->config['url'] ?? '', [
                    'to' => $log->recipient, 'message' => $log->message, 'sender_id' => $cred->config['sender_id'] ?? null,
                ]);
                $log->status = $res->successful() ? 'sent' : 'failed';
                $log->provider_response = substr($res->body(), 0, 1000);
            }
        } catch (\Throwable $e) {
            $log->status = 'failed';
            $log->provider_response = $e->getMessage();
        }
        $log->save();
    }
}
