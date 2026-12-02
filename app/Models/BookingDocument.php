<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class BookingDocument extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'booking_id',
        'booking_requirement_id',
        'nomor_dokumen',
        'tanggal_dokumen',
        'file_path',
        'file_name',
        'file_size',
        'file_type',
        'status_verifikasi',
        'catatan',
        'admin_id',
    ];

    protected $casts = [
        'tanggal_dokumen' => 'date',
        'file_size' => 'integer',
    ];

    protected static function booted(): void
    {
        // Tanggal Keputusan Gubernur memulai batas 3 bulan penandatanganan PKS: setiap pencatatan/perubahan dijejak.
        static::created(function (BookingDocument $document): void {
            $document->recordKepgubAudit(null, null);
        });

        static::updated(function (BookingDocument $document): void {
            if ($document->wasChanged(['tanggal_dokumen', 'nomor_dokumen'])) {
                $document->recordKepgubAudit(
                    $document->getOriginal('nomor_dokumen'),
                    $document->getOriginal('tanggal_dokumen'),
                );
            }
        });
    }

    private function recordKepgubAudit(?string $oldNumber, mixed $oldDate): void
    {
        $booking = $this->booking;

        if (! $booking || $this->requirement?->kode !== 'REQ_KEPUTUSAN_GUBERNUR') {
            return;
        }

        $format = fn (mixed $date): string => $date ? Carbon::parse($date)->format('d/m/Y') : '-';
        $new = "No. {$this->nomor_dokumen}, tanggal {$format($this->tanggal_dokumen)}";

        $booking->statusChangeReason = $oldNumber === null && $oldDate === null
            ? "Keputusan Gubernur dicatat: {$new}"
            : "Data Keputusan Gubernur diubah dari No. {$oldNumber}, tanggal {$format($oldDate)} menjadi {$new}";

        $booking->recordStatusHistory($booking->status, $booking->status);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(BookingRequirement::class, 'booking_requirement_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function getDownloadUrlAttribute(): ?string
    {
        if (! $this->file_path) {
            return null;
        }

        return route('booking.documents.view', $this);
    }

    public function getDirectDownloadUrlAttribute(): ?string
    {
        if (! $this->file_path) {
            return null;
        }

        return route('booking.documents.download', $this);
    }

    /**
     * Cek apakah dokumen ini dapat dilihat dan diunduh oleh pemohon.
     */
    public function isViewableByApplicant(): bool
    {
        return $this->requirement?->isViewableByApplicant() ?? true;
    }
}
