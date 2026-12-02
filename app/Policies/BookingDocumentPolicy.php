<?php

namespace App\Policies;

use App\Models\BookingDocument;
use App\Models\User;

class BookingDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    /**
     * Admin aktif; pemohon hanya untuk dokumen miliknya yang boleh dilihat pemohon
     * (arsip internal UPTD tidak dipublikasikan).
     */
    public function view(User $user, BookingDocument $document): bool
    {
        if ($user->isAdmin()) {
            return $this->isActiveAdmin($user);
        }

        $booking = $document->booking;

        return $booking !== null
            && $booking->isApplicant($user)
            && $document->isViewableByApplicant();
    }

    public function download(User $user, BookingDocument $document): bool
    {
        return $this->view($user, $document);
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function update(User $user, BookingDocument $document): bool
    {
        return $this->isActiveAdmin($user);
    }

    /**
     * Dokumen adalah bukti arsip: hanya Kepala UPTD yang boleh menghapus.
     */
    public function delete(User $user, BookingDocument $document): bool
    {
        return $user->isKepalaUptd();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isKepalaUptd();
    }

    private function isActiveAdmin(User $user): bool
    {
        return $user->isAdmin() && $user->is_active;
    }
}
