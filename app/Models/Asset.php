<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Asset extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'kode_aset',
        'nomor_urut_excel',
        'nama_objek',
        'slug',
        'bentuk_objek',
        'status_pengelola',
        'luas_tanah',
        'luas_bangunan',
        'alamat',
        'kabupaten_kota',
        'latitude',
        'longitude',
        'status_ketersediaan',
        'booking_opened_at',
        'booking_deadline_at',
        'estimasi_tarif_tahunan',
        'tampilkan_harga',
        'peruntukan',
        'deskripsi',
        'foto_utama',
        'foto_galeri',
        'site_plan_url',
        'site_plan_type',
        'tipe_aset',
        'terima_sewa_sebagian',
        'video_path',
        'video_url',
        'fasilitas',
        'is_featured',
    ];

    protected $casts = [
        'luas_tanah' => 'decimal:2',
        'luas_bangunan' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'estimasi_tarif_tahunan' => 'decimal:2',
        'tampilkan_harga' => 'boolean',
        'foto_galeri' => 'array',
        'fasilitas' => 'array',
        'is_featured' => 'boolean',
        'terima_sewa_sebagian' => 'boolean',
        'booking_opened_at' => 'datetime',
        'booking_deadline_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function ($asset) {
            if (empty($asset->slug)) {
                $asset->slug = Str::slug($asset->nama_objek).'-'.Str::random(5);
            }
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('thumbnail')
            ->singleFile();

        $this->addMediaCollection('gallery');
    }

    public function getThumbnailUrlAttribute(): string
    {
        if (! empty($this->foto_utama)) {
            if (str_starts_with($this->foto_utama, 'http://') || str_starts_with($this->foto_utama, 'https://')) {
                return $this->foto_utama;
            }

            return Storage::disk('public')->url($this->foto_utama);
        }

        $media = $this->getFirstMedia('thumbnail');
        if ($media) {
            return $media->getUrl();
        }

        return 'https://images.unsplash.com/photo-1582407947304-fd86f028f716?auto=format&fit=crop&w=800&q=80';
    }

    /**
     * Galeri multi-foto aset (foto lapangan dari berbagai sudut)
     *
     * @return array<string>
     */
    public function getGalleryUrlsAttribute(): array
    {
        $urls = [];

        // 1. Foto utama sebagai foto pertama di galeri
        $urls[] = $this->thumbnail_url;

        // 2. Foto galeri tambahan jika diunggah admin
        if (! empty($this->foto_galeri) && is_array($this->foto_galeri)) {
            foreach ($this->foto_galeri as $item) {
                if (str_starts_with($item, 'http://') || str_starts_with($item, 'https://')) {
                    $urls[] = $item;
                } else {
                    $urls[] = Storage::disk('public')->url($item);
                }
            }
        }

        // 3. Spatie Media Gallery
        foreach ($this->getMedia('gallery') as $media) {
            $urls[] = $media->getUrl();
        }

        // 4. Default fallback jika hanya ada foto utama
        if (count($urls) === 1) {
            $urls = array_merge($urls, [
                'https://images.unsplash.com/photo-1500382017468-9049fed747ef?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1628744448840-55bdb2497bd4?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1545324418-cc1a3fa10c00?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1512917774080-9991f1c4c750?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1582407947304-fd86f028f716?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1513694203232-719a280e022f?auto=format&fit=crop&w=1200&q=80',
                'https://images.unsplash.com/photo-1500076656116-558758c991c1?auto=format&fit=crop&w=1200&q=80',
            ]);
        }

        return array_slice(array_values(array_unique($urls)), 0, 10);
    }

    public function hasVideo(): bool
    {
        return ! empty($this->video_path) || ! empty($this->video_url);
    }

    public function isVideoDirectFile(): bool
    {
        if (! empty($this->video_path)) {
            return true;
        }

        if (empty($this->video_url)) {
            return false;
        }

        $url = strtolower((string) $this->video_url);

        return str_ends_with($url, '.mp4') || str_ends_with($url, '.webm') || str_ends_with($url, '.ogg') || str_ends_with($url, '.mov');
    }

    public function getVideoPlayUrlAttribute(): ?string
    {
        if (! empty($this->video_path)) {
            return Storage::disk('public')->url($this->video_path);
        }

        if (empty($this->video_url)) {
            return null;
        }

        return $this->video_url;
    }

    public function getVideoEmbedUrlAttribute(): ?string
    {
        if (empty($this->video_url)) {
            return $this->video_play_url;
        }

        $url = trim((string) $this->video_url);

        // YouTube full URL atau short URL
        if (preg_match('/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/ ]{11})/i', $url, $matches)) {
            return 'https://www.youtube.com/embed/'.$matches[1].'?rel=0&autoplay=0';
        }

        // Vimeo URL
        if (preg_match('/vimeo\.com\/(?:channels\/(?:\w+\/)?|groups\/([^\/]*)\/videos\/|album\/(\d+)\/video\/|)(\d+)/i', $url, $matches)) {
            return 'https://player.vimeo.com/video/'.($matches[3] ?? $matches[1]);
        }

        return $this->video_play_url;
    }

    public function getSitePlanImageUrlAttribute(): ?string
    {
        if (empty($this->site_plan_url)) {
            return null;
        }

        if (str_starts_with($this->site_plan_url, 'http://') || str_starts_with($this->site_plan_url, 'https://')) {
            return $this->site_plan_url;
        }

        return Storage::disk('public')->url($this->site_plan_url);
    }

    public function hasSitePlan(): bool
    {
        return ! empty($this->site_plan_url);
    }

    public function pemanfaatan(): HasMany
    {
        return $this->hasMany(AssetPemanfaatan::class);
    }

    public function pemanfaatanAktif(): HasOne
    {
        return $this->hasOne(AssetPemanfaatan::class)->latestOfMany();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(AssetUnit::class)->orderBy('nomor_unit');
    }

    public function availableUnits(): HasMany
    {
        return $this->hasMany(AssetUnit::class)
            ->where(function ($q) {
                $q->where('status_ketersediaan', 'tersedia')
                    ->orWhere(function ($q2) {
                        $q2->where('status_ketersediaan', 'proses_booking')
                            ->whereNotNull('booking_deadline_at')
                            ->where('booking_deadline_at', '>=', now());
                    });
            })
            ->orderBy('nomor_unit');
    }

    /**
     * Hanya aset tunggal yang ditandai admin yang menerima permohonan sewa sebagian.
     */
    public function acceptsPartialLease(): bool
    {
        return (bool) $this->terima_sewa_sebagian && ! $this->isMultiUnit();
    }

    /**
     * Batas luas (m²) yang dapat diminta: luas bangunan untuk objek bangunan, selain itu luas tanah.
     */
    public function maxPartialArea(): float
    {
        $isBuilding = in_array($this->bentuk_objek, ['Bangunan', 'Gedung', 'Ruko'], true);
        $primary = (float) ($isBuilding ? $this->luas_bangunan : $this->luas_tanah);

        return $primary > 0 ? $primary : (float) ($isBuilding ? $this->luas_tanah : $this->luas_bangunan);
    }

    /**
     * Luas (m²) yang sudah disewa lewat PKS yang masih berjalan. Permohonan tanpa luas berarti seluruh objek.
     * Dihitung dari basis data (bukan relasi termuat) karena dipakai sebagai penjaga di dalam transaksi.
     */
    public function committedArea(?int $exceptBookingId = null): float
    {
        $capacity = $this->maxPartialArea();

        return (float) $this->bookings()
            ->leaseNotEnded()
            ->where('status', 'contract_signed')
            ->when($exceptBookingId, fn ($q) => $q->where('id', '!=', $exceptBookingId))
            ->get(['id', 'luas_diminta'])
            ->sum(fn (Booking $booking): float => $booking->luas_diminta !== null ? (float) $booking->luas_diminta : $capacity);
    }

    /**
     * Sisa luas (m²) yang masih dapat disewakan. Permohonan yang masih berproses tidak mengurangi sisa luas.
     */
    public function remainingArea(?int $exceptBookingId = null): float
    {
        return max(0.0, $this->maxPartialArea() - $this->committedArea($exceptBookingId));
    }

    /**
     * Sisa luas (m²) objek sewa sebagian yang sebagiannya sudah disewa lewat PKS, atau null bila tidak relevan.
     * Dipakai untuk label katalog/beranda; query hanya jalan untuk aset yang ditandai menerima sewa sebagian.
     */
    public function partialLeaseRemainingArea(): ?float
    {
        if (! $this->terima_sewa_sebagian || ! $this->acceptsPartialLease() || $this->committedArea() <= 0) {
            return null;
        }

        $remaining = $this->remainingArea();

        return $remaining > 0 ? $remaining : null;
    }

    /**
     * Label singkat sisa luas, mis. "Sebagian disewa · sisa 600 m²", atau null.
     */
    public function getPartialLeaseLabelAttribute(): ?string
    {
        $remaining = $this->partialLeaseRemainingArea();

        return $remaining === null
            ? null
            : 'Sebagian disewa · sisa '.rtrim(rtrim(number_format($remaining, 2, ',', '.'), '0'), ',').' m²';
    }

    /**
     * Objek sewa sebagian yang sebagian luasnya sedang disewa tetapi masih bersisa (status tetap tersedia/proses).
     */
    public function scopeSebagianDisewa($query)
    {
        return $query->where('terima_sewa_sebagian', true)
            ->where('status_ketersediaan', '!=', 'tersewa')
            ->whereHas('bookings', fn ($q) => $q->leaseNotEnded()->where('status', 'contract_signed'));
    }

    /**
     * Harga tampil ke publik hanya bila saklar global ON dan pilihan aset ini ON.
     */
    public function showsPriceToPublic(): bool
    {
        return AppSetting::publicPricesEnabled() && (bool) $this->tampilkan_harga;
    }

    public function isMultiUnit(): bool
    {
        if ($this->tipe_aset === 'kompleks_multi_unit') {
            return true;
        }

        return $this->units()->exists();
    }

    public function getTotalUnitsCountAttribute(): int
    {
        return $this->units()->count();
    }

    public function getAvailableUnitsCountAttribute(): int
    {
        return $this->availableUnits()->count();
    }

    public function getRentPriceRangeAttribute(): string
    {
        if (! $this->isMultiUnit()) {
            if (! $this->estimasi_tarif_tahunan || $this->estimasi_tarif_tahunan <= 0) {
                return 'Sesuai Penilaian Resmi';
            }

            return 'Rp '.number_format($this->estimasi_tarif_tahunan, 0, ',', '.').' / thn';
        }

        $min = $this->units()->min('tarif_tahunan');
        $max = $this->units()->max('tarif_tahunan');

        if (! $min || ! $max || $min <= 0) {
            return 'Rp 40.000.000 – Rp 90.000.000 / thn';
        }

        if ($min == $max) {
            return 'Rp '.number_format($min, 0, ',', '.').' / thn';
        }

        return 'Rp '.number_format($min, 0, ',', '.').' – Rp '.number_format($max, 0, ',', '.').' / thn';
    }

    public function activeBooking(): HasOne
    {
        return $this->hasOne(Booking::class)
            ->whereNotIn('status', ['rejected'])
            ->latestOfMany();
    }

    /**
     * Cek apakah aset masih membuka pengajuan minat (tersedia atau dalam jendela 5 hari kerja).
     */
    public function isBookingOpen(): bool
    {
        if ($this->status_ketersediaan === 'tersewa' || $this->status_ketersediaan === 'pemeliharaan') {
            return false;
        }

        if ($this->status_ketersediaan === 'tersedia') {
            return true;
        }

        if ($this->status_ketersediaan === 'proses_booking') {
            if (! $this->booking_deadline_at) {
                return false;
            }

            return now()->lte($this->booking_deadline_at);
        }

        return false;
    }

    /**
     * Cek apakah jendela pengajuan minat untuk aset ini telah ditutup.
     */
    public function isBookingClosed(): bool
    {
        if ($this->status_ketersediaan === 'tersedia') {
            return false;
        }

        if ($this->status_ketersediaan === 'proses_booking') {
            if ($this->booking_deadline_at) {
                return now()->gt($this->booking_deadline_at);
            }

            return true;
        }

        return true;
    }

    /**
     * Cek apakah aset sedang dalam proses administratif internal tanpa deadline publik.
     */
    public function isAdministrativeProcess(): bool
    {
        return $this->status_ketersediaan === 'proses_booking' && ! $this->booking_deadline_at;
    }

    /**
     * Teks sisa waktu batas akhir booking (humanized).
     */
    public function getRemainingBookingTimeAttribute(): ?string
    {
        if (! $this->booking_deadline_at || now()->gt($this->booking_deadline_at)) {
            return null;
        }

        $totalSeconds = (int) now()->diffInSeconds($this->booking_deadline_at);
        $days = (int) floor($totalSeconds / 86400);
        $hours = (int) floor(($totalSeconds % 86400) / 3600);
        $minutes = (int) floor(($totalSeconds % 3600) / 60);

        if ($days > 0) {
            return "{$days} hari {$hours} jam lagi";
        }

        if ($hours > 0) {
            return "{$hours} jam {$minutes} menit lagi";
        }

        return "{$minutes} menit lagi";
    }

    public function getRemainingSecondsAttribute(): int
    {
        if (! $this->booking_deadline_at || now()->gt($this->booking_deadline_at)) {
            return 0;
        }

        return (int) now()->diffInSeconds($this->booking_deadline_at);
    }

    public function getBookingDeadlineIsoAttribute(): ?string
    {
        return $this->booking_deadline_at?->toIso8601String();
    }

    /**
     * Scope aset yang siap diajukan sewa oleh calon mitra / publik:
     * 1. Status 'tersedia'
     * 2. Atau status 'proses_booking' yang jendela minatnya masih terbuka (dalam batas 5 hari kerja)
     */
    public function scopeSiapSewa($query)
    {
        return $query->where(function ($q) {
            $q->where('status_ketersediaan', 'tersedia')
                ->orWhere(function ($sub) {
                    $sub->where('status_ketersediaan', 'proses_booking')
                        ->whereNotNull('booking_deadline_at')
                        ->where('booking_deadline_at', '>=', now());
                });
        });
    }

    /**
     * Format tanggal dan jam batas akhir pengajuan booking resmi.
     */
    public function getFormattedBookingDeadlineAttribute(): ?string
    {
        if (! $this->booking_deadline_at) {
            return null;
        }

        return $this->booking_deadline_at->locale('id')->translatedFormat('l, d F Y \p\u\k\u\l H:i').' WIB';
    }

    /**
     * Sinkronisasi status ketersediaan dan deadline aset berdasarkan status booking yang ada.
     * Jika semua pemohon berstatus 'rejected', status aset otomatis kembali ke 'tersedia' dan deadline dibersihkan.
     */
    public function syncBookingStatus(): void
    {
        if ($this->syncStatusFromUnits()) {
            return;
        }

        $hasContract = $this->bookings()->leaseNotEnded()->where('status', 'contract_signed')->exists();
        if ($hasContract && $this->acceptsPartialLease() && $this->remainingArea() > 0) {
            $this->syncPartiallyLeasedStatus();

            return;
        }

        if ($hasContract) {
            $this->update(['status_ketersediaan' => 'tersewa']);

            return;
        }

        $activeBookings = $this->bookings()->leaseNotEnded()->whereNotIn('status', ['rejected', 'expired', 'cancelled'])->get();
        if ($activeBookings->isEmpty()) {
            // Semua pengajuan ditolak/gugur atau tidak ada peminat aktif -> reset ke tersedia & bersihkan deadline
            $this->update([
                'status_ketersediaan' => 'tersedia',
                'booking_opened_at' => null,
                'booking_deadline_at' => null,
            ]);

            return;
        }

        // Masih ada peminat aktif
        $updates = ['status_ketersediaan' => 'proses_booking'];
        if (! $this->booking_deadline_at) {
            $earliest = $activeBookings->sortBy('created_at')->first();
            $opened = $earliest?->created_at ?? now();
            $updates['booking_opened_at'] = $opened;
            $updates['booking_deadline_at'] = self::calculateBookingDeadline($opened);
        }

        $this->update($updates);
    }

    /**
     * Objek sewa sebagian yang sudah punya PKS tetapi masih bersisa luas: tetap terbuka untuk peminat lain.
     * PKS yang sudah berjalan tidak dihitung sebagai peminat. Selama masih ada permohonan yang berproses, aset
     * tetap dalam proses; bila tidak ada, aset kembali tersedia tanpa batas waktu pendaftaran.
     */
    private function syncPartiallyLeasedStatus(): void
    {
        $inProcess = $this->bookings()->whereNotIn('status', ['rejected', 'expired', 'cancelled', 'contract_signed'])->get();

        if ($inProcess->isEmpty()) {
            $this->update([
                'status_ketersediaan' => 'tersedia',
                'booking_opened_at' => null,
                'booking_deadline_at' => null,
            ]);

            return;
        }

        $updates = ['status_ketersediaan' => 'proses_booking'];
        if (! $this->booking_deadline_at) {
            $opened = $inProcess->sortBy('created_at')->first()?->created_at ?? now();
            $updates['booking_opened_at'] = $opened;
            $updates['booking_deadline_at'] = self::calculateBookingDeadline($opened);
        }

        $this->update($updates);
    }

    /**
     * Kompleks multi-unit: status induk diturunkan dari unitnya agar unit yang masih kosong tetap dapat dipesan.
     * Induk baru tersewa bila seluruh unit tersewa, tersedia bila masih ada unit kosong, selebihnya dalam proses.
     * Status unit harus sudah disinkronkan lebih dulu.
     *
     * @return bool true bila aset multi-unit dan statusnya telah diperbarui
     */
    private function syncStatusFromUnits(): bool
    {
        if (! $this->isMultiUnit()) {
            return false;
        }

        $statuses = $this->units()->pluck('status_ketersediaan');
        if ($statuses->isEmpty()) {
            return false;
        }

        if ($statuses->every(fn (string $status): bool => $status === 'tersewa')) {
            $this->update(['status_ketersediaan' => 'tersewa']);
        } elseif ($statuses->contains('tersedia')) {
            $this->update(['status_ketersediaan' => 'tersedia', 'booking_opened_at' => null, 'booking_deadline_at' => null]);
        } else {
            $this->update(['status_ketersediaan' => 'proses_booking']);
        }

        return true;
    }

    /**
     * Hitung deadline booking 5 hari kerja presisi:
     * - Hari klik dihitung sebagai hari kerja ke-1 (Senin-Jumat).
     * - Batas waktu adalah hari kerja ke-5 pukul 23:59:59 WIB.
     * - Akhir pekan (Sabtu & Minggu) tidak dihitung.
     */
    public static function calculateBookingDeadline(?\DateTimeInterface $from = null): Carbon
    {
        $start = $from ? Carbon::parse($from) : now();

        if ($start->isWeekend()) {
            $start = $start->nextWeekday();
        }

        return $start->addWeekdays(4)->endOfDay();
    }
}
