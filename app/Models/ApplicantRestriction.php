<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantRestriction extends Model
{
    public const KATEGORI_BATAL_DEMI_HUKUM = 'batal_demi_hukum';

    public const KATEGORI_ALASAN_LAIN = 'alasan_lain';

    /**
     * Apakah nomor dan tanggal surat wajib saat mencabut pembatasan. Ubah ke false bila UPTD memutuskan opsional.
     * Alasan pencabutan selalu wajib.
     */
    public const LIFT_LETTER_REQUIRED = true;

    public const ADMIN_BLOCK_MESSAGE = 'Pemohon ini tercatat pada Daftar Pembatasan Pemohon untuk aset ini sehingga pengajuan baru tidak dapat dibuat. Cabut pembatasan terlebih dahulu bila sudah diizinkan.';

    public const APPLICANT_BLOCK_MESSAGE = 'Pengajuan Anda untuk aset ini tidak dapat diproses saat ini. Silakan hubungi UPTD untuk informasi lebih lanjut.';

    public const STATUS_AKTIF = 'aktif';

    public const STATUS_DICABUT = 'dicabut';

    /**
     * @var array<string, string>
     */
    public const KATEGORI_LABELS = [
        self::KATEGORI_BATAL_DEMI_HUKUM => 'Batal demi hukum (melewati batas 3 bulan sejak Kepgub)',
        self::KATEGORI_ALASAN_LAIN => 'Alasan lain',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_AKTIF => 'Aktif',
        self::STATUS_DICABUT => 'Dicabut',
    ];

    protected $fillable = [
        'booking_id',
        'asset_id',
        'tipe_pemohon',
        'nama_pemohon',
        'nik',
        'nib',
        'npwp',
        'nik_penanggung_jawab',
        'email',
        'nomor_whatsapp',
        'kategori_alasan',
        'catatan',
        'cancelled_by',
        'cancelled_at',
        'status',
        'nomor_surat_pencabutan',
        'tanggal_surat_pencabutan',
        'alasan_pencabutan',
        'lifted_by',
        'lifted_at',
    ];

    protected $casts = [
        'cancelled_at' => 'datetime',
        'tanggal_surat_pencabutan' => 'date',
        'lifted_at' => 'datetime',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function lifter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_AKTIF);
    }

    /**
     * Entri aktif pada aset ini yang cocok dengan salah satu identitas. NIK pemohon dan NIK penanggung jawab
     * dibandingkan silang; NIB dengan NIB; NPWP dengan NPWP. Nilai kosong tidak pernah cocok.
     *
     * @param  array<string, mixed>  $identity  kunci nik, nib, npwp, nik_penanggung_jawab
     */
    public static function blocking(int $assetId, array $identity): ?self
    {
        $niks = array_values(array_unique(array_filter([
            Booking::digitsOnly($identity['nik'] ?? null),
            Booking::digitsOnly($identity['nik_penanggung_jawab'] ?? null),
        ])));
        $nib = Booking::digitsOnly($identity['nib'] ?? null);
        $npwp = Booking::digitsOnly($identity['npwp'] ?? null);

        if ($niks === [] && $nib === null && $npwp === null) {
            return null;
        }

        return static::query()
            ->active()
            ->where('asset_id', $assetId)
            ->where(function (Builder $query) use ($niks, $nib, $npwp): void {
                if ($niks !== []) {
                    $query->orWhereIn('nik', $niks)->orWhereIn('nik_penanggung_jawab', $niks);
                }
                if ($nib !== null) {
                    $query->orWhere('nib', $nib);
                }
                if ($npwp !== null) {
                    $query->orWhere('npwp', $npwp);
                }
            })
            ->orderBy('id')
            ->first();
    }

    public function getKategoriLabelAttribute(): string
    {
        return self::KATEGORI_LABELS[$this->kategori_alasan] ?? (string) $this->kategori_alasan;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }
}
