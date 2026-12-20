<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Members pay the paybill with their FOSA account number; templates edited by staff are left alone. */
return new class extends Migration
{
    private const TEXTS = [
        'Pay via Paybill {Paybill} Account {MemberNo}.' => 'Deposit via Paybill {Paybill} Account {FosaAccount}.',
        'Please pay via Paybill {Paybill} Account {MemberNo}.' => 'Please deposit via Paybill {Paybill} Account {FosaAccount}.',
    ];

    public function up(): void
    {
        $this->swap(self::TEXTS);
    }

    public function down(): void
    {
        $this->swap(array_flip(self::TEXTS));
    }

    private function swap(array $texts): void
    {
        foreach (DB::table('sms_templates')->get(['id', 'body']) as $t) {
            $body = strtr($t->body, $texts);
            if ($body !== $t->body) {
                DB::table('sms_templates')->where('id', $t->id)->update(['body' => $body]);
            }
        }
    }
};
