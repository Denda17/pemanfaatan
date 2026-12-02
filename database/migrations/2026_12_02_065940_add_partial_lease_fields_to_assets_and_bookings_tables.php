<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->boolean('terima_sewa_sebagian')->default(false)->after('tipe_aset')
                ->comment('Aset tunggal yang boleh disewa sebagian (pemohon mengisi luas diminta)');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('luas_diminta', 12, 2)->nullable()->after('rencana_peruntukan');
            $table->text('keterangan_lokasi_sebagian')->nullable()->after('luas_diminta');
        });

        // Seragamkan nilai tipe_aset: form admin sebelumnya menyimpan 'multi_unit'.
        DB::table('assets')->where('tipe_aset', 'multi_unit')->update(['tipe_aset' => 'kompleks_multi_unit']);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['luas_diminta', 'keterangan_lokasi_sebagian']);
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn('terima_sewa_sebagian');
        });
    }
};
