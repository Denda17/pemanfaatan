<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nominal setoran pertama yang disahkan petugas pada skema sekaligus
     * (skema bertahap mencatatnya pada baris Termin 1 di booking_payments).
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->decimal('nominal_disetor_pertama', 15, 2)->nullable()->after('total_nilai_sewa');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn('nominal_disetor_pertama');
        });
    }
};
