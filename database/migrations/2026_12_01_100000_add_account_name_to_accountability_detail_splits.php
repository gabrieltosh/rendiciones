<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reparto del gasto entre varias cuentas (tipos de gasto): se guarda en
 * accountability_detail_splits con dimension = 0, code = código de la cuenta y
 * account_name = nombre o alias elegido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accountability_detail_splits', function (Blueprint $table) {
            $table->string('account_name')->nullable()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('accountability_detail_splits', function (Blueprint $table) {
            $table->dropColumn('account_name');
        });
    }
};
