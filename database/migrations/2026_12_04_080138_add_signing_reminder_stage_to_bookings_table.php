<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tahap pengingat batas PKS terakhir yang sudah dikirim (30, 14, 7 hari, atau 0 = batas terlewat),
     * agar setiap tahap hanya terkirim sekali.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedSmallInteger('signing_reminder_stage')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('signing_reminder_stage');
        });
    }
};
