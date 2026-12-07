<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tanggal akhir sewa yang sudah diingatkan ke penyewa. Pengingat dikirim sekali per tanggal akhir,
     * sehingga perpanjangan (tanggal akhir berubah) otomatis mengaktifkan pengingat berikutnya.
     */
    public function up(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->date('pengingat_jatuh_tempo_untuk')->nullable()->after('tanggal_akhir');
        });
    }

    public function down(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->dropColumn('pengingat_jatuh_tempo_untuk');
        });
    }
};
