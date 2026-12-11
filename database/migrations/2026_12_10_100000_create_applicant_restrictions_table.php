<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_restrictions', function (Blueprint $table) {
            $table->id();
            // Catatan pembatasan tidak boleh hilang walau permohonan dihapus: relasi dilepas, baris dipertahankan.
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('asset_id')->constrained()->restrictOnDelete();
            $table->string('tipe_pemohon')->nullable();
            $table->string('nama_pemohon');
            $table->string('nik')->nullable()->index();
            $table->string('nib')->nullable()->index();
            $table->string('npwp')->nullable()->index();
            $table->string('nik_penanggung_jawab')->nullable()->index();
            $table->string('email')->nullable()->index();
            $table->string('nomor_whatsapp')->nullable();
            $table->string('kategori_alasan');
            $table->text('catatan')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at');
            $table->string('status')->default('aktif')->index();
            $table->string('nomor_surat_pencabutan')->nullable();
            $table->date('tanggal_surat_pencabutan')->nullable();
            $table->text('alasan_pencabutan')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->timestamps();

            $table->index(['asset_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_restrictions');
    }
};
