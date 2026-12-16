<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->decimal('faktor_penyesuaian', 4, 2)->nullable()->after('estimasi_tarif_tahunan_saat_pks');
        });
    }

    public function down(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->dropColumn('faktor_penyesuaian');
        });
    }
};
