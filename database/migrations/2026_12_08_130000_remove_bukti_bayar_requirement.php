<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Bukti setor kini hanya lewat setoran termin (BookingPayment, termin 1 untuk kedua skema),
     * sehingga persyaratan dokumen "Bukti Bayar (oleh mitra)" tidak dipakai lagi.
     */
    public function up(): void
    {
        $ids = DB::table('booking_requirements')->where('kode', 'REQ_BUKTI_BAYAR')->pluck('id');

        DB::table('booking_documents')->whereIn('booking_requirement_id', $ids)->delete();
        DB::table('booking_requirements')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        // Persyaratan lama sengaja tidak dipulihkan.
    }
};
