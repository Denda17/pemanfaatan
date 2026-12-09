<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Surat Pemberitahuan Pembayaran (kode billing resmi) kini satu sumber: baris BookingPayment per termin,
     * lengkap dengan nomor dan tanggal surat. Persyaratan dokumen duplikatnya dihapus.
     */
    public function up(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->string('nomor_surat', 100)->nullable()->after('kode_bayar_file_name');
            $table->date('tanggal_surat')->nullable()->after('nomor_surat');
        });

        $ids = DB::table('booking_requirements')->where('kode', 'REQ_PEMBERITAHUAN_PEMBAYARAN')->pluck('id');

        DB::table('booking_documents')->whereIn('booking_requirement_id', $ids)->delete();
        DB::table('booking_requirements')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->dropColumn(['nomor_surat', 'tanggal_surat']);
        });
    }
};
