<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin menentukan apakah estimasi tarif sewa boleh ditampilkan ke publik; aset lama tetap menampilkan harga.
     */
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->boolean('tampilkan_harga')->default(true)->after('estimasi_tarif_tahunan');
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn('tampilkan_harga');
        });
    }
};
