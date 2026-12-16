<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->string('id_registrasi_skpd', 50)->nullable()->unique();
            $table->date('tanggal_penetapan_skpd')->nullable();
            $table->string('skpd_file_path')->nullable();
            $table->string('skpd_file_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->dropUnique(['id_registrasi_skpd']);
            $table->dropColumn(['id_registrasi_skpd', 'tanggal_penetapan_skpd', 'skpd_file_path', 'skpd_file_name']);
        });
    }
};
