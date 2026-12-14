<?php

namespace App\Policies;

use App\Models\BookingPayment;
use App\Models\User;

/**
 * Hak akses setoran termin. Kepala UPTD hanya mengontrol dan menerima laporan (melihat);
 * pencatatan, penerbitan kode billing, dan verifikasi setoran dilakukan admin aktif non-kepala.
 */
class BookingPaymentPolicy
{
    /** Status setoran yang menjadi bukti keuangan dan tidak boleh dihapus oleh siapa pun. */
    public const UNDELETABLE_STATUSES = ['lunas', 'pending_verifikasi'];

    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function view(User $user, BookingPayment $payment): bool
    {
        if ($user->isAdmin()) {
            return $this->isActiveAdmin($user);
        }

        return (bool) $payment->booking?->isApplicant($user);
    }

    public function create(User $user): bool
    {
        return $this->isPetugas($user);
    }

    public function update(User $user, BookingPayment $payment): bool
    {
        return $this->isPetugas($user);
    }

    /**
     * Setoran lunas atau menunggu verifikasi adalah bukti pembayaran: tidak dapat dihapus.
     */
    public function delete(User $user, BookingPayment $payment): bool
    {
        return $this->isPetugas($user)
            && ! in_array($payment->status_pembayaran, self::UNDELETABLE_STATUSES, true);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /** Menerbitkan atau memperbarui surat pemberitahuan pembayaran (kode billing). */
    public function issueCode(User $user, BookingPayment $payment): bool
    {
        return $this->isPetugas($user);
    }

    /** Mengesahkan lunas atau menolak bukti setor. */
    public function verify(User $user, BookingPayment $payment): bool
    {
        return $this->isPetugas($user);
    }

    private function isActiveAdmin(User $user): bool
    {
        return $user->isAdmin() && $user->is_active;
    }

    private function isPetugas(User $user): bool
    {
        return $this->isActiveAdmin($user) && ! $user->is_kepala_uptd;
    }
}
