<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Identitas wajib pemohon (angka saja): dipakai untuk pencocokan pada Daftar Pembatasan.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('nik', 16)->nullable()->after('nik_atau_nib')->index();
            $table->string('nib', 13)->nullable()->after('nik')->index();
            $table->string('npwp', 16)->nullable()->after('nib')->index();
            $table->string('nik_penanggung_jawab', 16)->nullable()->after('npwp')->index();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['nik']);
            $table->dropIndex(['nib']);
            $table->dropIndex(['npwp']);
            $table->dropIndex(['nik_penanggung_jawab']);
            $table->dropColumn(['nik', 'nib', 'npwp', 'nik_penanggung_jawab']);
        });
    }
};
