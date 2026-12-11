<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tahap pengingat jatuh tempo termin terakhir yang sudah dikirim (30 atau 7 hari sebelum jatuh tempo),
     * agar setiap tahap hanya terkirim sekali per termin.
     */
    public function up(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('reminder_stage')->nullable()->after('status_pembayaran');
        });
    }

    public function down(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->dropColumn('reminder_stage');
        });
    }
};
