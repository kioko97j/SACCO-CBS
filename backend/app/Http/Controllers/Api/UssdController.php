<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChannelSession;
use App\Models\ChannelUser;
use App\Models\Loan;
use App\Models\LoanGuarantor;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\LoanService;
use App\Services\MpesaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * USSD gateway callback (Africa's Talking style: sessionId, phoneNumber, text "1*2*500").
 * The registered phone identifies the member; the PIN is the first input of every session.
 */
class UssdController extends Controller
{
    public function handle(Request $r)
    {
        try {
            return $this->process($r);
        } catch (\App\Exceptions\BusinessException $e) {
            return response('END '.$e->getMessage(), 200)->header('Content-Type', 'text/plain');
        } catch (\Throwable $e) {
            report($e);

            return response('END Service temporarily unavailable. Please try again later.', 200)->header('Content-Type', 'text/plain');
        }
    }

    protected function process(Request $r)
    {
        $phone = normalize_phone((string) $r->input('phoneNumber'));
        $text = (string) $r->input('text');
        $parts = $text === '' ? [] : explode('*', $text);
        $name = setting('institution.short_name', 'SACCO');
        $m = $phone ? Member::where('phone', $phone)->where('status', 'active')->first() : null;
        $cu = $m ? ChannelUser::where('member_id', $m->id)->first() : null;

        $reply = function (string $msg, bool $end = false) use ($r, $m, $phone, $parts) {
            ChannelSession::create(['member_id' => $m?->id, 'channel' => 'ussd', 'session_id' => $r->input('sessionId'), 'phone' => $phone,
                'action' => $parts[1] ?? 'menu', 'status' => $end ? 'end' : 'con', 'data' => ['depth' => count($parts)]]);

            return response(($end ? 'END ' : 'CON ').$msg, 200)->header('Content-Type', 'text/plain');
        };

        if (! $m) {
            return $reply("This number is not registered with {$name}. Visit a branch to register.", true);
        }
        if (! $cu || $cu->status !== 'active' || ! $cu->pin_hash) {
            return $reply("Digital banking is not active. Activate via the {$name} app/portal or visit a branch.", true);
        }
        if (! $parts) {
            return $reply("Welcome to {$name}\nEnter your PIN:");
        }
        if (! Hash::check($parts[0], $cu->pin_hash)) {
            $cu->increment('failed_attempts');
            if ($cu->failed_attempts >= (int) setting('channels.max_pin_attempts', 3)) {
                $cu->update(['status' => 'blocked']);

                return $reply('Too many wrong PIN attempts. Your access is blocked. Contact the SACCO.', true);
            }

            return $reply('Wrong PIN. Please try again.', true);
        }
        $cu->update(['failed_attempts' => 0, 'last_login_at' => now(), 'last_channel' => 'ussd']);
        $choice = $parts[1] ?? null;
        $fmt = fn ($v) => 'KES '.number_format((float) $v, 2);

        switch ($choice) {
            case null:
                return $reply("1. Balances\n2. Mini statement\n3. Deposit/Repay (M-Pesa)\n4. Withdraw to M-Pesa\n5. Loan limit\n6. Instant loan\n7. Guarantee requests");

            case '1':
                $lines = $m->accounts()->where('status', '!=', 'closed')->get()->map(fn ($a) => $a->product_name.': '.$fmt($a->balance))->all();
                foreach ($m->loans()->where('status', 'disbursed')->get() as $l) {
                    $lines[] = "Loan {$l->loan_no}: ".$fmt($l->totalOutstanding());
                }

                return $reply(implode("\n", $lines) ?: 'No accounts.', true);

            case '2':
                $acc = $m->account('savings') ?? $m->account('deposit');
                $rows = $acc ? $acc->transactions()->orderByDesc('id')->limit(5)->get()->map(fn ($t) => $t->transaction_date->format('d/m').' '.($t->credit > 0 ? '+' : '-').number_format($t->credit ?: $t->debit))->all() : [];

                return $reply(($acc?->product_name ?? 'Account')."\n".(implode("\n", $rows) ?: 'No transactions'), true);

            case '3':
                if (! isset($parts[2])) {
                    return $reply("Pay to:\n1. Deposits\n2. Shares\n3. Loan".(is_dt_sacco() ? "\n4. Savings" : ''));
                }
                if (! isset($parts[3])) {
                    return $reply('Enter amount:');
                }
                $target = ['1' => 'deposit', '2' => 'share', '3' => 'loan', '4' => 'savings'][$parts[2]] ?? 'default';
                $loanId = $target === 'loan' ? $m->loans()->where('status', 'disbursed')->orderBy('id')->value('id') : null;
                app(MpesaService::class)->stkPush($m, $target, $loanId, (float) $parts[3], $phone, 'ussd');

                return $reply('You will receive an M-Pesa prompt. Enter your M-Pesa PIN to complete.', true);

            case '4':
                $acc = $m->account('savings');
                if (! $acc) {
                    return $reply('You do not have a withdrawable savings account.', true);
                }
                if (! isset($parts[2])) {
                    return $reply('Available '.$fmt($acc->available_balance)."\nEnter amount:");
                }
                $b = app(MpesaService::class)->requestB2c(['member' => $m, 'account' => $acc, 'amount' => (float) $parts[2], 'originator_type' => 'withdrawal', 'remarks' => 'USSD withdrawal',
                    'needs_approval' => (float) $parts[2] > (float) setting('mpesa.b2c_approval_threshold', 300000)]);

                return $reply($b->status === 'awaiting_approval' ? 'Request received; pending approval.' : 'Withdrawal is being sent to your M-Pesa.', true);

            case '5':
            case '6':
                $p = LoanProduct::where('is_active', true)->where('product_kind', 'instant_mobile')->first();
                if (! $p) {
                    return $reply('Instant loans are not available.', true);
                }
                $e = app(LoanService::class)->eligibility($m, $p);
                if ($choice === '5' || ! $e['eligible']) {
                    return $reply("{$p->name} limit: ".$fmt($e['max_amount']).($e['eligible'] ? '' : "\n".implode('; ', array_slice(array_column(array_filter($e['checks'], fn ($c) => ! $c['passed']), 'check'), 0, 2))), true);
                }
                if (! isset($parts[2])) {
                    return $reply("Limit {$fmt($e['max_amount'])}\nEnter amount:");
                }
                $loan = app(LoanService::class)->apply($m, $p, ['amount' => (float) $parts[2], 'period_months' => $p->min_period, 'channel' => 'ussd', 'repayment_method' => 'mpesa']);

                return $reply("Loan {$loan->loan_no} approved. Funds are being sent to your M-Pesa.", true);

            case '7':
                $req = LoanGuarantor::where('guarantor_member_id', $m->id)->where('status', 'pending')->with('loan.member')->first();
                if (! $req) {
                    return $reply('No pending guarantee requests.', true);
                }
                if (! isset($parts[2])) {
                    return $reply("{$req->loan->member->full_name} requests you guarantee {$fmt($req->amount)} for {$req->loan->loan_no}\n1. Accept\n2. Decline");
                }
                app(LoanService::class)->respondGuarantee($req, $parts[2] === '1', 'ussd');

                return $reply($parts[2] === '1' ? 'Guarantee accepted.' : 'Guarantee declined.', true);
        }

        return $reply('Invalid choice.', true);
    }
}
