<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kontrak hasil aplikasi tertaut ke booking asalnya (unik: satu booking satu kontrak) dan ke akun penyewa.
     * Kontrak hasil impor Excel tetap null pada kedua kolom.
     */
    public function up(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->unique()->after('asset_id')
                ->constrained('bookings')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->after('booking_id')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('asset_pemanfaatan', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('booking_id');
        });
    }
};
