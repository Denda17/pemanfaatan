<?php

namespace App\Services;

use App\Models\ApplicantRestriction;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BookingCancellationService
{
    /**
     * Status yang masih boleh dibatalkan petugas.
     *
     * @var array<int, string>
     */
    public const CANCELLABLE_STATUSES = ['pending', 'document_review', 'beauty_contest', 'field_survey', 'negotiation', 'governor_approval', 'approved'];

    /**
     * Alasan pembatalan tidak dapat dilakukan, atau null bila boleh. Dipakai juga untuk menyembunyikan aksi.
     */
    public function blockReason(Booking $booking, ?User $admin = null): ?string
    {
        if ($admin !== null && (! $admin->isAdmin() || ! $admin->is_active || $admin->isKepalaUptd())) {
            return 'Hanya petugas aktif (bukan Kepala UPTD) yang dapat membatalkan pengajuan.';
        }

        if (! in_array($booking->status, self::CANCELLABLE_STATUSES, true)) {
            return 'Pengajuan dengan status ini tidak dapat dibatalkan.';
        }

        $firstDeposit = $booking->payments()
            ->where('termin_ke', 1)
            ->whereIn('status_pembayaran', ['pending_verifikasi', 'lunas'])
            ->exists();

        if ($firstDeposit) {
            return 'Setoran pertama sudah diunggah atau lunas; pengajuan tidak dapat dibatalkan.';
        }

        return null;
    }

    public function canCancel(Booking $booking, ?User $admin): bool
    {
        return $admin !== null && $this->blockReason($booking, $admin) === null;
    }

    /**
     * Batalkan pengajuan dan catat peminat pada Daftar Pembatasan Pemohon (langsung aktif).
     *
     * @throws \DomainException bila pembatalan tidak diizinkan
     */
    public function cancel(Booking $booking, User $admin, string $kategori, ?string $catatan): ApplicantRestriction
    {
        $catatan = filled($catatan) ? trim((string) $catatan) : null;

        if (! array_key_exists($kategori, ApplicantRestriction::KATEGORI_LABELS)) {
            throw new \DomainException('Kategori alasan pembatalan tidak dikenal.');
        }

        if ($kategori === ApplicantRestriction::KATEGORI_ALASAN_LAIN && mb_strlen((string) $catatan) < 10) {
            throw new \DomainException('Catatan wajib diisi (minimal 10 karakter) untuk alasan lain.');
        }

        return DB::transaction(function () use ($booking, $admin, $kategori, $catatan): ApplicantRestriction {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($reason = $this->blockReason($booking, $admin)) {
                throw new \DomainException($reason);
            }

            if ($kategori === ApplicantRestriction::KATEGORI_BATAL_DEMI_HUKUM && ! $booking->isSigningDeadlineLapsed()) {
                throw new \DomainException('Batas 3 bulan sejak Keputusan Gubernur belum terlampaui.');
            }

            $previousStatus = $booking->status;
            $label = ApplicantRestriction::KATEGORI_LABELS[$kategori];
            $booking->statusChangeReason = 'Dibatalkan petugas: '.$label.($catatan ? '. Catatan: '.$catatan : '');
            $booking->cancellationCategory = $kategori;

            // Riwayat status mencatat pelaku dari pengguna yang sedang masuk; pastikan itu petugas ini.
            $previous = Auth::user();
            Auth::setUser($admin);

            try {
                $booking->update(['status' => 'cancelled']);
            } finally {
                if ($previous !== null) {
                    Auth::setUser($previous);
                }
            }

            $restriction = ApplicantRestriction::create([
                'booking_id' => $booking->id,
                'asset_id' => $booking->asset_id,
                'tipe_pemohon' => $booking->tipe_pemohon,
                'nama_pemohon' => $booking->nama_pemohon,
                'nik' => $booking->nik,
                'nib' => $booking->nib,
                'npwp' => $booking->npwp,
                'nik_penanggung_jawab' => $booking->nik_penanggung_jawab,
                'email' => $booking->email,
                'nomor_whatsapp' => $booking->nomor_whatsapp,
                'kategori_alasan' => $kategori,
                'catatan' => $catatan,
                'cancelled_by' => $admin->id,
                'cancelled_at' => now(),
                'status' => ApplicantRestriction::STATUS_AKTIF,
            ]);

            AuditLog::create([
                'user_id' => $admin->id,
                'auditable_type' => ApplicantRestriction::class,
                'auditable_id' => $restriction->id,
                'booking_id' => $booking->id,
                'action' => 'pengajuan_dibatalkan_petugas',
                'new_values' => ['kategori_alasan' => $kategori, 'status_sebelumnya' => $previousStatus],
                'reason' => $catatan,
            ]);

            return $restriction;
        });
    }
}
