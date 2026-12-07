<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Berkas yang masih menunggu telaah milik pengajuan yang sudah ditolak/kedaluwarsa/dibatalkan
     * tidak akan diproses lagi.
     */
    public function up(): void
    {
        DB::table('booking_documents')
            ->where('status_verifikasi', 'pending')
            ->whereIn('booking_id', DB::table('bookings')->whereIn('status', ['rejected', 'expired', 'cancelled'])->select('id'))
            ->update(['status_verifikasi' => 'not_processed']);
    }

    public function down(): void
    {
        // Data fix satu arah: status lama tidak dapat dipulihkan dengan pasti.
    }
};
