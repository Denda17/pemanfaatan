<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantRestriction extends Model
{
    public const KATEGORI_BATAL_DEMI_HUKUM = 'batal_demi_hukum';

    public const KATEGORI_ALASAN_LAIN = 'alasan_lain';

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

    public function getKategoriLabelAttribute(): string
    {
        return self::KATEGORI_LABELS[$this->kategori_alasan] ?? (string) $this->kategori_alasan;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }
}
