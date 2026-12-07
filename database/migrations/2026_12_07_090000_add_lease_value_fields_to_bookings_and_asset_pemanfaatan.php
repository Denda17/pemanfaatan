<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nilai sewa sesuai PKS diinput petugas pada booking (wajib sebelum PKS ditandatangani) lalu disalin ke kontrak.
     * Kontrak juga menyimpan salinan estimasi tarif aset saat PKS terbit, agar laporan lama tidak ikut berubah
     * ketika tarif aset diperbarui.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('nilai_sewa_tahunan', 15, 2)->nullable()->after('skema_pembayaran');
            $table->decimal('total_nilai_sewa', 15, 2)->nullable()->after('nilai_sewa_tahunan');
        });

        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->decimal('estimasi_tarif_tahunan_saat_pks', 15, 2)->nullable()->after('total_sewa');
        });
    }

    public function down(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->dropColumn('estimasi_tarif_tahunan_saat_pks');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['nilai_sewa_tahunan', 'total_nilai_sewa']);
        });
    }
};
