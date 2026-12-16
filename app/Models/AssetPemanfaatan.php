<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetPemanfaatan extends Model
{
    use HasFactory;

    protected $table = 'asset_pemanfaatan';

    protected $fillable = [
        'asset_id',
        'booking_id',
        'user_id',
        'nomor_urut_excel',
        'jenis_pemanfaatan',
        'status_pengelola',
        'nama_mitra',
        'jenis_mitra',
        'kontak_mitra',
        'besaran_sewa_tahunan',
        'jangka_waktu_tahun',
        'jangka_waktu_teks',
        'total_sewa',
        'estimasi_tarif_tahunan_saat_pks',
        'faktor_penyesuaian',
        'mekanisme_pembayaran',
        'nomor_persetujuan',
        'nomor_kepgub',
        'nomor_perjanjian',
        'tanggal_awal',
        'tanggal_akhir',
        'status_perpanjangan',
        'kategori_status',
        'keterangan',
    ];

    protected $casts = [
        'besaran_sewa_tahunan' => 'decimal:2',
        'total_sewa' => 'decimal:2',
        'estimasi_tarif_tahunan_saat_pks' => 'decimal:2',
        'faktor_penyesuaian' => 'decimal:2',
        'jangka_waktu_tahun' => 'integer',
        'tanggal_awal' => 'date',
        'tanggal_akhir' => 'date',
        'pengingat_jatuh_tempo_untuk' => 'date',
    ];

    /** Jendela peringatan jatuh tempo (bulan), sama dengan yang dipakai bmd:check-expiring-leases. */
    public const EXPIRY_WARNING_MONTHS = 6;

    /** Status pada laporan sewa, dihitung dari tanggal sehingga tidak bergantung pada jadwal harian. */
    public const REPORT_STATUSES = [
        'aktif' => 'Aktif',
        'akan_berakhir' => 'Akan Berakhir',
        'berakhir' => 'Berakhir',
        'dalam_proses' => 'Dalam Proses',
    ];

    /**
     * Status laporan: kategori impor "dalam proses" dan "berakhir" diikuti apa adanya; sewa aktif menjadi
     * berakhir bila tanggal akhir lewat, atau akan berakhir bila tinggal dalam jendela peringatan.
     * Harus selalu sejalan dengan scopeStatusLaporan().
     */
    protected static function booted(): void
    {
        // Memindahkan akun penyewa pada kontrak hasil aplikasi juga memindahkan permohonannya, agar penyewa baru
        // dapat membuka halaman status dan dokumen serta menerima notifikasi pembayaran.
        static::updated(function (AssetPemanfaatan $lease): void {
            if ($lease->wasChanged('user_id') && $lease->user_id && $lease->booking_id) {
                $lease->transferBookingOwnership($lease->getOriginal('user_id'));
            }
        });
    }

    private function transferBookingOwnership(?int $previousOwnerId): void
    {
        $booking = $this->booking;
        $newOwner = $this->user;

        if (! $booking || ! $newOwner) {
            return;
        }

        $previousName = $previousOwnerId ? User::find($previousOwnerId)?->name : null;

        // Lewat query agar tidak memicu notifikasi perubahan booking.
        Booking::whereKey($booking->id)->update(['user_id' => $newOwner->id, 'email' => $newOwner->email]);

        $booking->refresh();
        $booking->statusChangeReason = 'Kepemilikan kontrak dipindahkan'.($previousName ? " dari {$previousName}" : '')." ke {$newOwner->name} ({$newOwner->email}).";
        $booking->recordStatusHistory($booking->status, $booking->status);
    }

    /**
     * Luas (m²) yang benar-benar disewa menurut permohonan: luas sebagian bila diisi, jumlah luas unit
     * yang dipilih, atau luas seluruh objek. Kontrak impor lama (tanpa permohonan) dikosongkan, tidak ditebak.
     */
    public function getLuasDisewaAttribute(): ?float
    {
        $booking = $this->booking;

        if (! $booking) {
            return null;
        }

        if ($booking->luas_diminta !== null) {
            return (float) $booking->luas_diminta;
        }

        $units = $booking->selected_units;

        if ($units->isNotEmpty()) {
            $total = (float) $units->sum(fn ($unit): float => (float) $unit->luas_bangunan > 0 ? (float) $unit->luas_bangunan : (float) $unit->luas_tanah);

            return $total > 0 ? $total : null;
        }

        $whole = (float) $this->asset?->maxPartialArea();

        return $whole > 0 ? $whole : null;
    }

    /**
     * Nilai yang dibayar tiap tahun pada skema bertahap (tarif dasar × faktor penyesuaian).
     * Kosong untuk pembayaran sekaligus, kontrak impor tanpa permohonan, atau tarif yang belum diisi.
     */
    public function getBayarPerTahunAttribute(): ?float
    {
        if ($this->besaran_sewa_tahunan === null) {
            return null;
        }

        if ($this->booking?->skema_pembayaran !== 'bertahap') {
            return null;
        }

        // Faktor dibekukan saat PKS terbit; kontrak tanpa snapshot memakai tabel yang berlaku.
        if ($this->faktor_penyesuaian !== null) {
            return round((float) $this->besaran_sewa_tahunan * (float) $this->faktor_penyesuaian, 2);
        }

        return $this->booking?->installmentAmount((float) $this->besaran_sewa_tahunan);
    }

    public function getStatusLaporanAttribute(): string
    {
        if (in_array($this->kategori_status, ['dalam_proses', 'berakhir'], true)) {
            return (string) $this->kategori_status;
        }

        if (! $this->tanggal_akhir) {
            return 'aktif';
        }

        $today = Carbon::today();
        $end = $this->tanggal_akhir->copy()->startOfDay();

        if ($end->lt($today)) {
            return 'berakhir';
        }

        return $end->lte($today->copy()->addMonthsNoOverflow(self::EXPIRY_WARNING_MONTHS)) ? 'akan_berakhir' : 'aktif';
    }

    /**
     * @param  Builder<AssetPemanfaatan>  $query
     * @return Builder<AssetPemanfaatan>
     */
    public function scopeStatusLaporan(Builder $query, string $status): Builder
    {
        $today = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addMonthsNoOverflow(self::EXPIRY_WARNING_MONTHS)->toDateString();
        $running = fn (Builder $q): Builder => $q->where(fn (Builder $q) => $q
            ->whereNull('kategori_status')
            ->orWhereNotIn('kategori_status', ['dalam_proses', 'berakhir']));

        return match ($status) {
            'dalam_proses' => $query->where('kategori_status', 'dalam_proses'),
            'berakhir' => $query->where(fn (Builder $q) => $q
                ->where('kategori_status', 'berakhir')
                ->orWhere(fn (Builder $q) => $running($q)->whereDate('tanggal_akhir', '<', $today))),
            'akan_berakhir' => $running($query)->whereDate('tanggal_akhir', '>=', $today)->whereDate('tanggal_akhir', '<=', $warningLimit),
            'aktif' => $running($query)->where(fn (Builder $q) => $q->whereNull('tanggal_akhir')->orWhereDate('tanggal_akhir', '>', $warningLimit)),
            default => $query,
        };
    }

    /**
     * Kontrak yang masa sewanya beririsan dengan tahun tersebut (kontrak tanpa tanggal tidak ikut).
     *
     * @param  Builder<AssetPemanfaatan>  $query
     * @return Builder<AssetPemanfaatan>
     */
    public function scopeAktifPadaTahun(Builder $query, int $year): Builder
    {
        return $query->whereDate('tanggal_awal', '<=', "{$year}-12-31")->whereDate('tanggal_akhir', '>=', "{$year}-01-01");
    }

    /**
     * Kontrak yang terlihat bagi penyewa: milik akunnya, atau berasal dari permohonan miliknya
     * (termasuk permohonan lama tanpa akun yang dicocokkan lewat email, sama seperti halaman Pengajuan Saya).
     *
     * @param  Builder<AssetPemanfaatan>  $query
     * @return Builder<AssetPemanfaatan>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('user_id', $user->id)
            ->orWhereHas('booking', fn (Builder $b) => $b
                ->where('user_id', $user->id)
                ->orWhere(fn (Builder $b) => $b->whereNull('user_id')->where('email', $user->email))));
    }

    /**
     * Alamat email untuk pengingat ke penyewa: akun portal, atau email pada permohonan asal.
     */
    public function reminderEmail(): ?string
    {
        return $this->user?->email ?: $this->booking?->email ?: null;
    }

    public function getPeruntukanAttribute(): ?string
    {
        return $this->booking?->rencana_peruntukan ?: $this->jenis_pemanfaatan;
    }

    public function getAsalDataLabelAttribute(): string
    {
        return $this->booking_id ? 'Aplikasi' : 'Impor Excel';
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(AssetPemanfaatanPayment::class, 'asset_pemanfaatan_id')->orderBy('termin_ke');
    }

    public function getTotalDisetorAttribute(): float
    {
        return (float) $this->payments()->where('status_pembayaran', 'lunas')->sum('nominal_disetor');
    }

    public function getSisaKewajibanAttribute(): float
    {
        $totalSewa = (float) ($this->total_sewa ?? 0);

        return max(0, $totalSewa - $this->total_disetor);
    }

    public function getPersentasePelunasanAttribute(): float
    {
        $totalSewa = (float) ($this->total_sewa ?? 0);
        if ($totalSewa <= 0) {
            return 100.0;
        }

        return min(100.0, round(($this->total_disetor / $totalSewa) * 100, 1));
    }

    /**
     * Format nomor telepon mitra ke standar internasional 62...
     */
    public function getFormattedPhoneAttribute(): ?string
    {
        if (empty($this->kontak_mitra)) {
            return null;
        }

        $phone = preg_replace('/[^0-9]/', '', (string) $this->kontak_mitra);
        if (str_starts_with($phone, '0')) {
            $phone = '62'.substr($phone, 1);
        } elseif (str_starts_with($phone, '8')) {
            $phone = '62'.$phone;
        }

        return $phone;
    }

    /**
     * Generate template pesan peringatan jatuh tempo resmi Permendagri 19/2016 untuk WhatsApp
     */
    public function getWhatsappReminderUrlAttribute(): ?string
    {
        $phone = $this->formatted_phone;
        $tglAkhir = $this->tanggal_akhir ? $this->tanggal_akhir->translatedFormat('d F Y') : '-';
        $namaAset = $this->asset?->nama_objek ?? 'Objek BMD Jabar';
        $pks = $this->nomor_perjanjian ?? '-';

        $text = "Yth. Pimpinan / Pengelola {$this->nama_mitra},\n\n"
            ."Kami dari *UPTD Pengamanan dan Pemanfaatan Aset BPKAD Provinsi Jawa Barat* menyampaikan pemberitahuan resmi bahwa Perjanjian Sewa Barang Milik Daerah (BMD) atas:\n"
            ."• *Objek Aset:* {$namaAset}\n"
            ."• *No. Perjanjian / PKS:* {$pks}\n"
            ."• *Batas Akhir Sewa:* {$tglAkhir}\n\n"
            ."Berdasarkan *Pasal 100 Permendagri No. 19 Tahun 2016*, permohonan perpanjangan sewa BMD wajib diajukan paling lambat *6 (enam) bulan* sebelum masa sewa berakhir.\n\n"
            ."Mohon kesediaan konfirmasi perpanjangan sewa atau persiapan serah terima kembali objek ke Pemprov Jawa Barat. Apabila ada pertanyaan, silakan membalas pesan ini.\n\n"
            ."Hormat kami,\n"
            .'*UPTD Pengamanan & Pemanfaatan Aset Jabar*';

        if ($phone) {
            return "https://api.whatsapp.com/send?phone={$phone}&text=".rawurlencode($text);
        }

        return 'https://api.whatsapp.com/send?text='.rawurlencode($text);
    }
}
