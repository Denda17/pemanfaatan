<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tanggal perjanjian pada dokumen PKS: patokan awal masa sewa aktif (berbeda dari tanggal penandatanganan).
     */
    public function up(): void
    {
        Schema::table('booking_documents', function (Blueprint $table) {
            $table->date('tanggal_perjanjian')->nullable()->after('tanggal_dokumen');
        });
    }

    public function down(): void
    {
        Schema::table('booking_documents', function (Blueprint $table) {
            $table->dropColumn('tanggal_perjanjian');
        });
    }
};
