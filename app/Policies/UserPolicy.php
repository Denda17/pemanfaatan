<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Hanya administrator aktif yang boleh mengelola pengguna.
     */
    public function viewAny(User $actor): bool
    {
        return $this->isActiveAdmin($actor);
    }

    public function view(User $actor, User $target): bool
    {
        return $this->isActiveAdmin($actor);
    }

    public function create(User $actor): bool
    {
        return $this->isActiveAdmin($actor);
    }

    public function update(User $actor, User $target): bool
    {
        return $this->isActiveAdmin($actor);
    }

    /**
     * Admin tidak boleh menghapus dirinya sendiri, Kepala UPTD, atau admin aktif terakhir.
     */
    public function delete(User $actor, User $target): bool
    {
        if (! $this->isActiveAdmin($actor) || $actor->is($target) || $target->is_kepala_uptd) {
            return false;
        }

        return ! ($this->isActiveAdmin($target) && User::activeAdminCount() <= 1);
    }

    public function deleteAny(User $actor): bool
    {
        return $this->isActiveAdmin($actor);
    }

    private function isActiveAdmin(User $user): bool
    {
        return $user->isAdmin() && $user->is_active;
    }
}
