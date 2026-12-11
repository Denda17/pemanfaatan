<?php

namespace App\Services;

use App\Models\ApplicantRestriction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ApplicantRestrictionService
{
    /**
     * Hanya admin aktif non-kepala yang dapat mencabut; entri harus masih aktif.
     */
    public function canLift(ApplicantRestriction $restriction, ?User $user): bool
    {
        return $user !== null
            && $user->isAdmin()
            && $user->is_active
            && ! $user->is_kepala_uptd
            && $restriction->status === ApplicantRestriction::STATUS_AKTIF;
    }

    /**
     * Cabut pembatasan (entri tidak dihapus, hanya berstatus dicabut).
     *
     * @throws \DomainException
     */
    public function lift(ApplicantRestriction $restriction, User $user, ?string $nomorSurat, mixed $tanggalSurat, ?string $alasan): ApplicantRestriction
    {
        if (! $user->isAdmin() || ! $user->is_active || $user->is_kepala_uptd) {
            throw new \DomainException('Hanya petugas aktif (bukan Kepala UPTD) yang dapat mencabut pembatasan.');
        }

        $nomorSurat = filled($nomorSurat) ? trim((string) $nomorSurat) : null;
        $tanggalSurat = filled($tanggalSurat) ? $tanggalSurat : null;
        $alasan = filled($alasan) ? trim((string) $alasan) : null;

        if ($alasan === null) {
            throw new \DomainException('Alasan pencabutan wajib diisi.');
        }

        if (ApplicantRestriction::LIFT_LETTER_REQUIRED && ($nomorSurat === null || $tanggalSurat === null)) {
            throw new \DomainException('Nomor surat dan tanggal surat pencabutan wajib diisi.');
        }

        return DB::transaction(function () use ($restriction, $user, $nomorSurat, $tanggalSurat, $alasan): ApplicantRestriction {
            $locked = ApplicantRestriction::query()->whereKey($restriction->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApplicantRestriction::STATUS_AKTIF) {
                throw new \DomainException('Pembatasan ini sudah dicabut.');
            }

            $locked->update([
                'status' => ApplicantRestriction::STATUS_DICABUT,
                'lifted_by' => $user->id,
                'lifted_at' => now(),
                'nomor_surat_pencabutan' => $nomorSurat,
                'tanggal_surat_pencabutan' => $tanggalSurat,
                'alasan_pencabutan' => $alasan,
            ]);

            return $locked;
        });
    }
}
