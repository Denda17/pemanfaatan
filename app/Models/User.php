<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'tipe_pemohon',
        'nik',
        'nib',
        'npwp',
        'phone',
        'instansi',
        'alamat',
        'is_active',
    ];

    private ?bool $hasLease = null;

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_kepala_uptd' => 'boolean',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isAdmin() && $this->is_active;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Kepala UPTD: admin aktif dengan kewenangan tambahan (misalnya memulihkan permohonan yang ditolak).
     */
    /**
     * Boleh melihat nilai sewa dan kontak penyewa pada Laporan Sewa serta mengekspornya.
     * Semua admin aktif boleh (Kepala UPTD berperan mengontrol dan menerima laporan, bukan satu-satunya
     * pengelola data). Satu pintu agar kebijakannya mudah diubah.
     */
    public function canViewLeaseReportValues(): bool
    {
        return $this->isAdmin() && (bool) $this->is_active;
    }

    public function isKepalaUptd(): bool
    {
        return $this->isAdmin() && $this->is_active && (bool) $this->is_kepala_uptd;
    }

    /**
     * Tetapkan pengguna ini sebagai satu-satunya Kepala UPTD (jabatan sebelumnya dialihkan).
     */
    public function makeKepalaUptd(): void
    {
        DB::transaction(function () {
            static::query()->where('is_kepala_uptd', true)->where('id', '!=', $this->id)->update(['is_kepala_uptd' => false]);
            $this->forceFill(['is_kepala_uptd' => true])->save();
        });
    }

    public static function activeAdminCount(): int
    {
        return static::query()->where('role', 'admin')->where('is_active', true)->count();
    }

    public function isPemohon(): bool
    {
        return $this->role === 'peminat';
    }

    /**
     * Penyewa punya kontrak sewa, berjalan maupun sudah berakhir (kontrak yang masih diproses tidak dihitung).
     * Menu "Sewa Saya" tampil bila benar, supaya riwayat tetap terjangkau setelah sewa berakhir.
     */
    public function hasLease(): bool
    {
        return $this->hasLease ??= $this->isPemohon()
            && AssetPemanfaatan::query()
                ->visibleTo($this)
                ->where(fn ($q) => $q->whereNull('kategori_status')->orWhere('kategori_status', '!=', 'dalam_proses'))
                ->exists();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}
