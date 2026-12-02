<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Follow-up via WhatsApp dihapus dari alur: status "contacted" tidak lagi dipakai.
     * Riwayat status lama tidak diubah (tetap tampil dengan label arsip).
     */
    public function up(): void
    {
        DB::table('bookings')->where('status', 'contacted')->update(['status' => 'document_review']);
    }

    public function down(): void
    {
        // Tidak dapat dipulihkan: baris yang dipetakan tidak diketahui.
    }
};
