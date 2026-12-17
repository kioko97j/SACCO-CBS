<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Account;
use App\Models\FixedDeposit;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MpesaB2cRequest;
use App\Models\MpesaReferenceCode;
use App\Models\MpesaShortcode;
use App\Models\MpesaStkRequest;
use App\Models\MpesaTransaction;
use App\Models\NumberSequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Module 11: M-Pesa integration through Safaricom Daraja.
 * C2B Paybill, STK Push (M-Pesa Express) + query, B2C, transaction status, account balance, reversal.
 *
 * Setting "mpesa.simulation_mode" lets the whole flow run locally without Safaricom:
 * API calls are skipped and callbacks are generated internally.
 */
class MpesaService
{
    public function __construct(
        protected AccountService $accounts,
        protected PostingService $posting,
        protected SmsService $sms,
    ) {}

    public function simulation(): bool
    {
        return (bool) setting('mpesa.simulation_mode', true);
    }

    public function paybill(): MpesaShortcode
    {
        return MpesaShortcode::where('type', 'paybill')->where('is_active', true)->orderBy('id')->first()
            ?? throw new BusinessException('No active M-Pesa Paybill configured (M-Pesa Setup > Shortcodes).');
    }

    public function b2cShortcode(): MpesaShortcode
    {
        return MpesaShortcode::where('type', 'b2c')->where('is_active', true)->orderBy('id')->first()
            ?? throw new BusinessException('No active M-Pesa B2C shortcode configured.');
    }

    protected function baseUrl(MpesaShortcode $sc): string
    {
        return $sc->environment === 'production' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
    }

    protected function callback(string $path): string
    {
        return rtrim((string) setting('mpesa.callback_base_url', config('app.url')), '/').'/api/mpesa/'.$path;
    }

    /** OAuth token (valid ~1 hour) cached per shortcode. */
    public function token(MpesaShortcode $sc): string
    {
        return Cache::remember("mpesa.token.{$sc->id}", 3300, function () use ($sc) {
            $s = $sc->secrets ?? [];
            $res = Http::withBasicAuth($s['consumer_key'] ?? '', $s['consumer_secret'] ?? '')->timeout(30)
                ->get($this->baseUrl($sc).'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            if (! $res->successful() || ! $res->json('access_token')) {
                throw new BusinessException('M-Pesa authentication failed: '.$res->body());
            }

            return $res->json('access_token');
        });
    }

    protected function call(MpesaShortcode $sc, string $path, array $body): array
    {
        $res = Http::withToken($this->token($sc))->timeout(45)->acceptJson()->post($this->baseUrl($sc).$path, $body);
        Log::info("Daraja {$path}", ['request' => array_diff_key($body, ['Password' => 1, 'SecurityCredential' => 1]), 'response' => $res->json()]);
        if (! $res->successful()) {
            throw new BusinessException('M-Pesa request failed: '.($res->json('errorMessage') ?? $res->body()));
        }

        return $res->json() ?? [];
    }

    protected function securityCredential(MpesaShortcode $sc): string
    {
        $s = $sc->secrets ?? [];
        if (! empty($s['security_credential'])) {
            return $s['security_credential'];
        }
        $cert = storage_path("app/mpesa/{$sc->environment}.cer");
        if (! empty($s['initiator_password']) && is_file($cert)) {
            openssl_public_encrypt($s['initiator_password'], $enc, file_get_contents($cert), OPENSSL_PKCS1_PADDING);

            return base64_encode($enc);
        }
        throw new BusinessException('Initiator security credential is not configured for shortcode '.$sc->shortcode);
    }

    // ================================================================== Register URL

    public function registerUrls(MpesaShortcode $sc): array
    {
        if ($this->simulation()) {
            $sc->update(['urls_registered_at' => now()]);

            return ['simulated' => true];
        }
        $r = $this->call($sc, '/mpesa/c2b/v2/registerurl', [
            'ShortCode' => $sc->shortcode,
            'ResponseType' => $sc->validation_timeout_action,
            'ConfirmationURL' => $this->callback('c2b/confirmation'),
            'ValidationURL' => $this->callback('c2b/validation'),
        ]);
        $sc->update(['urls_registered_at' => now()]);

        return $r;
    }

    // ================================================================== Reference resolution (section 14.3)

    /** @return array{member: ?Member, target: string, target_id: ?int, label: string}|null */
    public function resolveReference(?string $ref, ?string $msisdn = null): ?array
    {
        $raw = strtoupper(preg_replace('/\s+/', '', (string) $ref));

        if ($raw !== '') {
            if ($stk = MpesaStkRequest::where('internal_ref', $raw)->first()) {
                return ['member' => $stk->member, 'target' => $stk->target_type, 'target_id' => $stk->target_id, 'label' => 'STK '.$raw];
            }
            if ($acc = Account::where('account_no', $raw)->first()) {
                return ['member' => $acc->member, 'target' => 'account', 'target_id' => $acc->id, 'label' => $acc->account_no];
            }
            if ($loan = Loan::where('loan_no', $raw)->whereIn('status', ['disbursed'])->first()) {
                return ['member' => $loan->member, 'target' => 'loan', 'target_id' => $loan->id, 'label' => $loan->loan_no];
            }
            if (preg_match('/^([A-Z]?)(\d+)[#\-\.\/_]*([A-Z]*)$/', $raw, $mm)) {
                $suffix = $mm[3];
                $member = $this->findMemberByNumber($mm[1], $mm[2]);
                if ($member) {
                    if ($suffix === '') {
                        return ['member' => $member, 'target' => 'default', 'target_id' => null, 'label' => $member->member_no];
                    }
                    $code = MpesaReferenceCode::where('code', $suffix)->where('is_active', true)->first();
                    if ($code && $code->accept_mpesa) {
                        $targetId = null;
                        if ($code->product_id && in_array($code->target_type, ['savings', 'deposit', 'share'])) {
                            $targetId = Account::where('member_id', $member->id)->where('product_type', $code->target_type)->where('product_id', $code->product_id)->value('id');

                            return $targetId ? ['member' => $member, 'target' => 'account', 'target_id' => $targetId, 'label' => "{$member->member_no}#{$suffix}"] : null;
                        }
                        if ($code->target_type === 'savings' && ! is_dt_sacco()) {
                            return null;
                        }

                        return ['member' => $member, 'target' => $code->target_type, 'target_id' => null, 'label' => "{$member->member_no}#{$suffix}"];
                    }

                    return null;
                }
                // National ID number (e.g. applicants paying registration fee)
                if ($suffix === '' && $mm[1] === '' && ($byId = Member::where('id_number', $mm[2])->first())) {
                    return ['member' => $byId, 'target' => 'default', 'target_id' => null, 'label' => 'ID '.$mm[2]];
                }
            }
        }
        // Phone number or blank: only when the payer's phone uniquely matches a member
        $phone = normalize_phone($raw !== '' && preg_match('/^\+?\d{9,12}$/', $raw) ? $raw : $msisdn);
        if ($phone && strlen($phone) === 12) {
            $matches = Member::where('phone', $phone)->whereIn('status', ['active', 'dormant', 'applicant'])->get();
            if ($matches->count() === 1) {
                return ['member' => $matches->first(), 'target' => 'default', 'target_id' => null, 'label' => 'Phone '.$phone];
            }
        }

        return null;
    }

    protected function findMemberByNumber(string $prefixLetter, string $digits): ?Member
    {
        $seq = NumberSequence::where('key', 'member')->first();
        $prefix = $seq->prefix ?? 'M';
        $pad = $seq->padding ?? 6;
        if ($prefixLetter !== '' && $prefixLetter !== $prefix) {
            return null;
        }
        if (strlen($digits) > $pad) {
            return null;
        }
        $no = $prefix.str_pad(ltrim($digits, '0') === '' ? '0' : $digits, $pad, '0', STR_PAD_LEFT);

        return Member::where('member_no', $no)->first();
    }

    // ================================================================== C2B (section 14.6)

    /** Validation URL: must answer within seconds (light queries only). */
    public function validateC2b(array $p): array
    {
        $sc = MpesaShortcode::where('shortcode', $p['BusinessShortCode'] ?? '')->first();
        $amount = (float) ($p['TransAmount'] ?? 0);
        if ($sc && ($amount < (float) $sc->min_amount || $amount > (float) $sc->max_amount)) {
            return ['ResultCode' => 'C2B00013', 'ResultDesc' => 'Invalid Amount'];
        }
        $r = $this->resolveReference($p['BillRefNumber'] ?? '', $p['MSISDN'] ?? null);
        if ($r && in_array($r['member']->status, ['withdrawn', 'deceased'])) {
            return ['ResultCode' => 'C2B00012', 'ResultDesc' => 'Invalid Account Number'];
        }
        if (! $r && $sc?->reject_unresolved) {
            return ['ResultCode' => 'C2B00012', 'ResultDesc' => 'Invalid Account Number'];
        }

        return ['ResultCode' => '0', 'ResultDesc' => 'Accepted'];
    }

    /** Confirmation URL: store raw, dedupe on TransID, acknowledge, then post. */
    public function confirmC2b(array $p, string $source = 'c2b'): MpesaTransaction
    {
        $tx = MpesaTransaction::firstOrCreate(['trans_id' => $p['TransID']], [
            'transaction_type' => $p['TransactionType'] ?? 'Pay Bill',
            'source' => $source,
            'trans_time' => isset($p['TransTime']) ? Carbon::createFromFormat('YmdHis', $p['TransTime']) : now(),
            'amount' => $p['TransAmount'],
            'shortcode' => $p['BusinessShortCode'] ?? null,
            'bill_ref' => $p['BillRefNumber'] ?? null,
            'msisdn' => $p['MSISDN'] ?? null,
            'payer_name' => trim(($p['FirstName'] ?? '').' '.($p['MiddleName'] ?? '').' '.($p['LastName'] ?? '')),
            'org_balance' => is_numeric($p['OrgAccountBalance'] ?? null) ? $p['OrgAccountBalance'] : null,
            'raw' => $p,
            'status' => 'received',
        ]);
        if ($tx->wasRecentlyCreated) {
            try {
                $this->process($tx);
            } catch (\Throwable $e) {
                Log::error('M-Pesa posting failed: '.$e->getMessage(), ['trans_id' => $tx->trans_id]);
                $tx->update(['notes' => $e->getMessage()]);
                $this->toSuspense($tx->fresh(), $e->getMessage());
            }
        }

        return $tx->fresh();
    }

    public function process(MpesaTransaction $tx): void
    {
        if ($tx->status !== 'received') {
            return;
        }
        $sc = MpesaShortcode::where('shortcode', $tx->shortcode)->first() ?? $this->paybill();
        $r = $this->resolveReference($tx->bill_ref, $tx->msisdn);
        if (! $r) {
            $this->toSuspense($tx, 'Reference could not be resolved');

            return;
        }
        $j = $this->accounts->receive([
            'member' => $r['member'], 'target' => $r['target'], 'target_id' => $r['target_id'], 'amount' => (float) $tx->amount,
            'debit_gl' => $sc->collection_gl_id ?: '@mpesa_paybill', 'channel' => 'mpesa', 'source' => 'mpesa', 'type' => 'DEP-MPESA',
            'reference' => $tx->trans_id, 'narration' => "M-Pesa {$tx->trans_id} {$tx->payer_name} Acc {$tx->bill_ref}",
        ]);
        $tx->update(['status' => 'posted', 'member_id' => $r['member']->id, 'resolved_target' => $r['label'], 'journal_id' => $j->id]);
    }

    protected function toSuspense(MpesaTransaction $tx, string $why): void
    {
        if ($tx->journal_id) {
            return;
        }
        $sc = MpesaShortcode::where('shortcode', $tx->shortcode)->first();
        $j = $this->posting->post([
            'narration' => "Unidentified M-Pesa {$tx->trans_id} {$tx->payer_name} Acc '{$tx->bill_ref}'", 'source' => 'mpesa', 'type' => 'MPESA-SUSP',
            'channel' => 'mpesa', 'reference' => $tx->trans_id, 'lines' => [
                ['gl' => $sc?->collection_gl_id ?: '@mpesa_paybill', 'debit' => $tx->amount],
                ['gl' => $sc?->suspense_gl_id ?: '@mpesa_suspense', 'credit' => $tx->amount],
            ],
        ]);
        $tx->update(['status' => 'suspense', 'journal_id' => $j->id, 'notes' => $why]);
    }

    /** Suggested matches for a suspense item (similar member numbers, names, ID numbers). */
    public function suggestions(MpesaTransaction $tx): array
    {
        $digits = preg_replace('/\D/', '', (string) $tx->bill_ref);
        $names = array_filter(explode(' ', (string) $tx->payer_name));
        $q = Member::query()->whereIn('status', ['active', 'applicant', 'dormant'])->where(function ($q) use ($digits, $names) {
            if ($digits) {
                $q->orWhere('member_no', 'like', '%'.substr($digits, -4).'%')->orWhere('id_number', $digits);
            }
            foreach (array_slice($names, 0, 2) as $n) {
                if (strlen($n) > 2) {
                    $q->orWhere('first_name', $n)->orWhere('last_name', $n);
                }
            }
        });

        return $q->limit(10)->get(['id', 'member_no', 'first_name', 'last_name', 'id_number', 'phone'])->all();
    }

    /** Allocate a suspense item (after checker approval). */
    public function allocateSuspense(MpesaTransaction $tx, Member $m, string $target, ?int $targetId): void
    {
        DB::transaction(function () use ($tx, $m, $target, $targetId) {
            $tx = MpesaTransaction::lockForUpdate()->find($tx->id);
            if ($tx->status !== 'suspense') {
                throw new BusinessException('Item is no longer in suspense.');
            }
            $sc = MpesaShortcode::where('shortcode', $tx->shortcode)->first();
            $j = $this->accounts->receive([
                'member' => $m, 'target' => $target, 'target_id' => $targetId, 'amount' => (float) $tx->amount,
                'debit_gl' => $sc?->suspense_gl_id ?: '@mpesa_suspense', 'channel' => 'mpesa', 'source' => 'mpesa', 'type' => 'SUSP-ALLOC',
                'reference' => $tx->trans_id, 'narration' => "Suspense allocation M-Pesa {$tx->trans_id}",
            ]);
            $tx->update(['status' => 'allocated', 'member_id' => $m->id, 'resolved_target' => $target, 'allocated_by' => staff_id(), 'notes' => trim($tx->notes."\nAllocated in {$j->journal_no}")]);
        });
    }

    // ================================================================== STK Push (section 14.7)

    public function stkPush(?Member $m, string $target, ?int $targetId, float $amount, ?string $phone, string $channel = 'app'): MpesaStkRequest
    {
        $amount = round($amount);
        if ($amount < 1) {
            throw new BusinessException('Minimum STK amount is KES 1.');
        }
        $phone = normalize_phone($phone ?: $m?->phone);
        if (! $phone || strlen($phone) !== 12) {
            throw new BusinessException('A valid Safaricom phone number is required (2547XXXXXXXX).');
        }
        if ($target === 'loan' && $targetId && ! Loan::where('member_id', $m?->id)->whereKey($targetId)->exists()) {
            throw new BusinessException('Loan does not belong to member.');
        }
        $sc = $this->paybill();
        $req = MpesaStkRequest::create([
            'internal_ref' => 'STK'.strtoupper(Str::random(7)),
            'member_id' => $m?->id, 'target_type' => $target, 'target_id' => $targetId, 'amount' => $amount, 'phone' => $phone,
            'channel' => $channel, 'status' => 'pending', 'initiated_by' => auth()->user() instanceof \App\Models\User ? staff_id() : null,
        ]);

        if ($this->simulation()) {
            $req->update(['checkout_request_id' => 'ws_CO_SIM'.$req->id, 'merchant_request_id' => 'SIM-'.$req->id]);
            // Simulate the member entering their PIN: Safaricom calls back with success
            $this->stkCallback(['Body' => ['stkCallback' => [
                'MerchantRequestID' => 'SIM-'.$req->id, 'CheckoutRequestID' => 'ws_CO_SIM'.$req->id, 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully. (simulated)',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => 'SIM'.strtoupper(Str::random(7))],
                    ['Name' => 'TransactionDate', 'Value' => now()->format('YmdHis')], ['Name' => 'PhoneNumber', 'Value' => $phone],
                ]],
            ]]]);

            return $req->fresh();
        }

        $ts = now()->format('YmdHis');
        $s = $sc->secrets ?? [];
        $r = $this->call($sc, '/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $sc->shortcode,
            'Password' => base64_encode($sc->shortcode.($s['passkey'] ?? '').$ts),
            'Timestamp' => $ts,
            'TransactionType' => 'CustomerPayBillOnline',
            'Amount' => (int) $amount,
            'PartyA' => $phone,
            'PartyB' => $sc->shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $this->callback('stk/callback'),
            'AccountReference' => $req->internal_ref,
            'TransactionDesc' => ucfirst($target).' payment',
        ]);
        $req->update(['checkout_request_id' => $r['CheckoutRequestID'] ?? null, 'merchant_request_id' => $r['MerchantRequestID'] ?? null]);

        return $req->fresh();
    }

    public function stkCallback(array $payload): void
    {
        $cb = $payload['Body']['stkCallback'] ?? [];
        $req = MpesaStkRequest::where('checkout_request_id', $cb['CheckoutRequestID'] ?? '')->first();
        if (! $req || $req->status !== 'pending') {
            return;
        }
        $code = (string) ($cb['ResultCode'] ?? '');
        if ($code !== '0') {
            $req->update(['status' => $code === '1032' ? 'cancelled' : ($code === '1037' ? 'timeout' : 'failed'), 'result_code' => $code, 'result_desc' => $cb['ResultDesc'] ?? null]);
            if ($req->member) {
                $this->sms->notify($req->member, 'stk_failed', ['Amount' => $req->amount, 'Reason' => $cb['ResultDesc'] ?? 'failed']);
            }

            return;
        }
        $items = collect($cb['CallbackMetadata']['Item'] ?? [])->mapWithKeys(fn ($i) => [$i['Name'] => $i['Value'] ?? null]);
        $receipt = $items['MpesaReceiptNumber'];
        $req->update(['status' => 'success', 'result_code' => '0', 'result_desc' => $cb['ResultDesc'] ?? null, 'mpesa_receipt' => $receipt]);

        DB::transaction(function () use ($req, $items, $receipt) {
            $tx = MpesaTransaction::firstOrCreate(['trans_id' => $receipt], [
                'transaction_type' => 'CustomerPayBillOnline', 'source' => 'stk', 'trans_time' => now(), 'amount' => $items['Amount'] ?? $req->amount,
                'shortcode' => $this->paybill()->shortcode, 'bill_ref' => $req->internal_ref, 'msisdn' => (string) ($items['PhoneNumber'] ?? $req->phone),
                'payer_name' => $req->member?->full_name, 'raw' => $items->all(), 'status' => 'received', 'stk_request_id' => $req->id,
            ]);
            if (! $tx->wasRecentlyCreated) {
                return; // already posted via C2B confirmation
            }
            if ($req->target_type === 'fd') {
                app(FixedDepositService::class)->fundFromMpesa(FixedDeposit::find($req->target_id), $tx);

                return;
            }
            $this->process($tx);
        });
    }

    public function stkQuery(MpesaStkRequest $req): array
    {
        if ($this->simulation() || $req->status !== 'pending') {
            return ['status' => $req->status];
        }
        $sc = $this->paybill();
        $ts = now()->format('YmdHis');
        $r = $this->call($sc, '/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $sc->shortcode, 'Password' => base64_encode($sc->shortcode.($sc->secrets['passkey'] ?? '').$ts),
            'Timestamp' => $ts, 'CheckoutRequestID' => $req->checkout_request_id,
        ]);
        $req->increment('query_attempts');
        if (isset($r['ResultCode']) && (string) $r['ResultCode'] !== '0') {
            $req->update(['status' => (string) $r['ResultCode'] === '1032' ? 'cancelled' : 'failed', 'result_code' => $r['ResultCode'], 'result_desc' => $r['ResultDesc'] ?? null]);
        }

        return $r;
    }

    // ================================================================== B2C (section 14.9)

    /**
     * $o: originator_type, originator_id, member, amount, account (source savings for withdrawals), phone?, remarks, needs_approval
     */
    public function requestB2c(array $o): MpesaB2cRequest
    {
        /** @var Member $m */
        $m = $o['member'];
        $amount = money($o['amount']);
        $phone = normalize_phone($m->phone);
        if (! empty($o['phone']) && normalize_phone($o['phone']) !== $phone) {
            throw new BusinessException('B2C payments are only sent to the member\'s verified registered phone number.');
        }
        $cool = (int) setting('mpesa.phone_change_cooloff_hours', 48);
        if ($m->phone_changed_at && $m->phone_changed_at->gt(now()->subHours($cool))) {
            throw new BusinessException("No M-Pesa payouts for {$cool} hours after a phone number change (SIM-swap control).");
        }
        $max = (float) setting('mpesa.b2c_max_per_transaction', 250000);
        if ($amount > $max) {
            throw new BusinessException('Amount exceeds the M-Pesa per-transaction limit of KES '.number_format($max));
        }
        $daily = (float) setting('mpesa.b2c_max_per_member_day', 150000);
        $today = (float) MpesaB2cRequest::where('member_id', $m->id)->whereIn('status', ['sent', 'success', 'pending_confirmation', 'queued', 'awaiting_approval'])->whereDate('created_at', today())->sum('amount');
        if ($o['originator_type'] === 'withdrawal' && $today + $amount > $daily) {
            throw new BusinessException('Amount exceeds the M-Pesa daily limit of KES '.number_format($daily).' per member.');
        }

        return DB::transaction(function () use ($o, $m, $amount, $phone) {
            $hold = null;
            $charge = 0;
            if (! empty($o['account'])) {
                /** @var Account $acc */
                $acc = $o['account'];
                $this->accounts->assertCanWithdraw($acc, $amount, 'mpesa');
                $charge = $this->accounts->withdrawalCharge($acc, $amount, 'mpesa')['total'];
                $hold = $this->accounts->placeHold($acc, money($amount + $charge), 'b2c_pending', 'B2C');
            }
            $b = MpesaB2cRequest::create([
                'internal_ref' => 'B2C'.strtoupper(Str::random(8)), 'originator_type' => $o['originator_type'], 'originator_id' => $o['originator_id'] ?? null,
                'member_id' => $m->id, 'account_id' => $o['account']?->id ?? null, 'hold_id' => $hold?->id, 'phone' => $phone, 'amount' => $amount,
                'charge' => $charge, 'status' => ! empty($o['needs_approval']) ? 'awaiting_approval' : 'queued',
                'initiated_by' => auth()->user() instanceof \App\Models\User ? staff_id() : null,
            ]);
            if (! empty($o['needs_approval'])) {
                app(ApprovalService::class)->submit('mpesa_b2c', "M-Pesa payout KES ".number_format($amount)." to {$m->full_name} ({$o['originator_type']})",
                    ['b2c_id' => $b->id, 'member_id' => $m->id], $amount, $b);
            } else {
                DB::afterCommit(fn () => $this->sendB2c($b->fresh()));
            }

            return $b;
        });
    }

    public function sendB2c(MpesaB2cRequest $b): void
    {
        if (! in_array($b->status, ['queued', 'awaiting_approval'])) {
            return;
        }
        $float = (float) ($this->b2cShortcode()->last_balance ?? 0);
        if ($float && $float < (float) setting('mpesa.float_alert_threshold', 500000)) {
            Log::warning('M-Pesa B2C float below threshold: '.$float);
        }
        if ($this->simulation()) {
            $b->update(['status' => 'sent', 'conversation_id' => 'AG_SIM_'.$b->id, 'originator_conversation_id' => $b->internal_ref]);
            $this->b2cResult(['Result' => ['ResultType' => 0, 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully. (simulated)',
                'OriginatorConversationID' => $b->internal_ref, 'ConversationID' => 'AG_SIM_'.$b->id, 'TransactionID' => 'SIMB'.strtoupper(Str::random(6))]]);

            return;
        }
        $sc = $this->b2cShortcode();
        try {
            $r = $this->call($sc, '/mpesa/b2c/v3/paymentrequest', [
                'OriginatorConversationID' => $b->internal_ref,
                'InitiatorName' => $sc->secrets['initiator_name'] ?? '',
                'SecurityCredential' => $this->securityCredential($sc),
                'CommandID' => $b->command_id,
                'Amount' => (int) round($b->amount),
                'PartyA' => $sc->shortcode,
                'PartyB' => $b->phone,
                'Remarks' => ucfirst(str_replace('_', ' ', $b->originator_type)),
                'QueueTimeOutURL' => $this->callback('b2c/timeout'),
                'ResultURL' => $this->callback('b2c/result'),
                'Occasion' => $b->internal_ref,
            ]);
            $b->update(['status' => 'sent', 'conversation_id' => $r['ConversationID'] ?? null, 'originator_conversation_id' => $r['OriginatorConversationID'] ?? $b->internal_ref]);
        } catch (\Throwable $e) {
            $this->failB2c($b, $e->getMessage());
        }
    }

    public function b2cResult(array $payload): void
    {
        $r = $payload['Result'] ?? [];
        $b = MpesaB2cRequest::where('conversation_id', $r['ConversationID'] ?? '-')->orWhere('originator_conversation_id', $r['OriginatorConversationID'] ?? '-')->first();
        if (! $b || $b->status === 'success') {
            return; // idempotent
        }
        if ((string) ($r['ResultCode'] ?? '') !== '0') {
            $this->failB2c($b, $r['ResultDesc'] ?? 'Failed', $r);

            return;
        }
        DB::transaction(function () use ($b, $r) {
            $b->update(['status' => 'success', 'mpesa_receipt' => $r['TransactionID'] ?? null, 'result_code' => '0', 'result_desc' => $r['ResultDesc'] ?? null, 'result_raw' => $r]);
            $gl = $this->b2cShortcode()->collection_gl_id ?: PostingService::glId('@mpesa_b2c');
            $ref = $r['TransactionID'] ?? $b->internal_ref;
            $j = match ($b->originator_type) {
                'withdrawal' => $this->accounts->withdraw(Account::find($b->account_id), (float) $b->amount, 'mpesa', $gl, ['hold_id' => $b->hold_id, 'reference' => $ref, 'narration' => "M-Pesa withdrawal {$ref}"]),
                'loan_disbursement' => tap(null, fn () => app(LoanService::class)->completeDisbursement(Loan::find($b->originator_id), 'mpesa', $gl, $ref)),
                'dividend' => tap(null, fn () => app(DividendService::class)->markPaid((int) $b->originator_id, $ref, $gl)),
                default => $this->posting->post(['narration' => "M-Pesa payout {$ref} ({$b->originator_type})", 'source' => 'mpesa', 'type' => 'B2C', 'channel' => 'mpesa', 'reference' => $ref, 'lines' => [
                    ['gl' => $b->originator_type === 'refund' ? '@mpesa_suspense' : '@member_refunds_payable', 'debit' => $b->amount, 'member_id' => $b->member_id],
                    ['gl' => $gl, 'credit' => $b->amount],
                ]]),
            };
            if ($j) {
                $b->update(['journal_id' => $j->id]);
            }
        });
    }

    public function b2cTimeout(array $payload): void
    {
        $r = $payload['Result'] ?? $payload;
        $b = MpesaB2cRequest::where('originator_conversation_id', $r['OriginatorConversationID'] ?? '-')->orWhere('conversation_id', $r['ConversationID'] ?? '-')->first();
        // Funds are never released or re-sent until the outcome is certain (prevents double payment)
        $b?->update(['status' => 'pending_confirmation', 'result_desc' => 'Queue timeout - awaiting transaction status']);
    }

    protected function failB2c(MpesaB2cRequest $b, string $reason, array $raw = []): void
    {
        $b->update(['status' => 'failed', 'result_desc' => $reason, 'result_raw' => $raw ?: null]);
        if ($b->hold_id) {
            $this->accounts->releaseHold(\App\Models\AccountHold::find($b->hold_id));
        }
        if ($b->originator_type === 'loan_disbursement') {
            Loan::whereKey($b->originator_id)->where('status', 'offer_accepted')->update(['status' => 'approved']);
        }
        if ($b->member) {
            $this->sms->notify($b->member, 'b2c_failed', ['Amount' => $b->amount, 'Reason' => $reason]);
        }
    }

    public function transactionStatus(string $transactionId, ?MpesaShortcode $sc = null): array
    {
        $sc ??= $this->b2cShortcode();
        if ($this->simulation()) {
            return ['simulated' => true];
        }

        return $this->call($sc, '/mpesa/transactionstatus/v1/query', [
            'Initiator' => $sc->secrets['initiator_name'] ?? '', 'SecurityCredential' => $this->securityCredential($sc),
            'CommandID' => 'TransactionStatusQuery', 'TransactionID' => $transactionId, 'PartyA' => $sc->shortcode, 'IdentifierType' => '4',
            'ResultURL' => $this->callback('status/result'), 'QueueTimeOutURL' => $this->callback('status/timeout'), 'Remarks' => 'Status', 'Occasion' => 'Status',
        ]);
    }

    public function accountBalance(MpesaShortcode $sc): array
    {
        if ($this->simulation()) {
            $bal = PostingService::glBalance((int) ($sc->collection_gl_id ?: PostingService::glId($sc->type === 'b2c' ? '@mpesa_b2c' : '@mpesa_paybill')));
            $sc->update(['last_balance' => abs($bal), 'balance_checked_at' => now()]);

            return ['simulated' => true, 'balance' => abs($bal)];
        }

        return $this->call($sc, '/mpesa/accountbalance/v1/query', [
            'Initiator' => $sc->secrets['initiator_name'] ?? '', 'SecurityCredential' => $this->securityCredential($sc), 'CommandID' => 'AccountBalance',
            'PartyA' => $sc->shortcode, 'IdentifierType' => '4', 'Remarks' => 'Float check',
            'QueueTimeOutURL' => $this->callback('balance/timeout'), 'ResultURL' => $this->callback('balance/result'),
        ]);
    }

    public function balanceResult(array $payload): void
    {
        $r = $payload['Result'] ?? [];
        $params = collect($r['ResultParameters']['ResultParameter'] ?? [])->mapWithKeys(fn ($p) => [$p['Key'] => $p['Value'] ?? null]);
        // AccountBalance: "Working Account|KES|1000.00|1000.00|0.00|0.00&Utility Account|KES|..."
        foreach (explode('&', (string) ($params['AccountBalance'] ?? '')) as $part) {
            $f = explode('|', $part);
            if (count($f) >= 3 && str_contains($f[0], 'Utility')) {
                MpesaShortcode::where('type', 'b2c')->update(['last_balance' => (float) $f[2], 'balance_checked_at' => now()]);
            }
        }
    }

    public function reversal(MpesaTransaction $tx, string $remarks): array
    {
        $sc = $this->b2cShortcode();
        if ($this->simulation()) {
            $tx->update(['status' => 'reversed', 'notes' => trim($tx->notes."\nReversal requested (simulated): {$remarks}")]);

            return ['simulated' => true];
        }

        return $this->call($sc, '/mpesa/reversal/v1/request', [
            'Initiator' => $sc->secrets['initiator_name'] ?? '', 'SecurityCredential' => $this->securityCredential($sc), 'CommandID' => 'TransactionReversal',
            'TransactionID' => $tx->trans_id, 'Amount' => (int) $tx->amount, 'ReceiverParty' => $tx->shortcode, 'RecieverIdentifierType' => '11',
            'ResultURL' => $this->callback('reversal/result'), 'QueueTimeOutURL' => $this->callback('reversal/timeout'), 'Remarks' => $remarks, 'Occasion' => 'Reversal',
        ]);
    }

    /** Sandbox / simulation helper: post a C2B payment as if Safaricom sent it. */
    public function simulateC2b(string $billRef, float $amount, string $msisdn, string $name = 'TEST PAYER'): MpesaTransaction
    {
        $sc = $this->paybill();
        if (! $this->simulation()) {
            $this->call($sc, '/mpesa/c2b/v1/simulate', ['ShortCode' => $sc->shortcode, 'CommandID' => 'CustomerPayBillOnline', 'Amount' => (int) $amount, 'Msisdn' => normalize_phone($msisdn), 'BillRefNumber' => $billRef]);
            throw new BusinessException('Simulation request sent to Safaricom sandbox. The confirmation callback will post it.');
        }
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');

        return $this->confirmC2b([
            'TransactionType' => 'Pay Bill', 'TransID' => 'SIM'.strtoupper(Str::random(7)), 'TransTime' => now()->format('YmdHis'), 'TransAmount' => $amount,
            'BusinessShortCode' => $sc->shortcode, 'BillRefNumber' => $billRef, 'MSISDN' => normalize_phone($msisdn), 'FirstName' => $first, 'LastName' => $last,
        ], 'simulated');
    }
}
