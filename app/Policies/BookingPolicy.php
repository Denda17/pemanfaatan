<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;

class BookingPolicy
{
    /**
     * Admin aktif mengelola seluruh permohonan lewat panel.
     */
    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    /**
     * Admin aktif, atau pemohon pemilik permohonan.
     */
    public function view(User $user, Booking $booking): bool
    {
        if ($user->isAdmin()) {
            return $this->isActiveAdmin($user);
        }

        return $booking->isApplicant($user);
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function update(User $user, Booking $booking): bool
    {
        return $this->isActiveAdmin($user);
    }

    /**
     * Permohonan adalah arsip: hanya Kepala UPTD yang boleh menghapus.
     */
    public function delete(User $user, Booking $booking): bool
    {
        return $user->isKepalaUptd();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isKepalaUptd();
    }

    /**
     * Memulihkan permohonan yang ditolak: kewenangan Kepala UPTD.
     */
    public function restoreRejected(User $user, Booking $booking): bool
    {
        return $user->isKepalaUptd() && $booking->status === 'rejected';
    }

    public function downloadTemplate(User $user, Booking $booking): bool
    {
        return $this->view($user, $booking);
    }

    /**
     * Aksi pemohon di portal: hanya pemilik permohonan (admin yang bukan pemohon tidak termasuk).
     * Status tertutup dan masa tenggang tetap dicek di controller agar pesannya ramah.
     */
    public function uploadDocuments(User $user, Booking $booking): bool
    {
        return $booking->isApplicant($user);
    }

    /**
     * Kode billing hanya dapat diminta pemohon setelah Keputusan Gubernur disahkan (status approved) dan
     * sewa berjalan; sebelum itu belum ada kewajiban setor.
     */
    public function requestTerminCode(User $user, Booking $booking): bool
    {
        return $booking->isApplicant($user) && in_array($booking->status, ['approved', 'contract_signed'], true);
    }

    public function uploadTermin(User $user, Booking $booking): bool
    {
        return $booking->isApplicant($user);
    }

    private function isActiveAdmin(User $user): bool
    {
        return $user->isAdmin() && $user->is_active;
    }
}
