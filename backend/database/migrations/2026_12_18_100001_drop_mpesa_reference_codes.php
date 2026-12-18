<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paybill payments are credited by FOSA savings account number only, so the
 * MemberNo#CODE reference codes (loans, shares, deposits) are no longer used.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('permissions')->where('code', 'like', 'mpesa.mpesa_reference_codes.%')->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
        Schema::dropIfExists('mpesa_reference_codes');
    }

    public function down(): void
    {
        // Not restored: reference codes were removed from the product.
    }
};
