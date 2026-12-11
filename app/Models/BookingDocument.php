<?php

namespace App\Models;

use App\Services\ContractIssuanceService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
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
        'tanggal_perjanjian',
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
        'tanggal_perjanjian' => 'date',
        'file_size' => 'integer',
    ];

    public const PKS_BLOCKED_MESSAGE = 'Dokumen Perjanjian Sewa (PKS) belum dapat dibuat, diubah, atau diverifikasi sebelum setoran uang sewa pertama diverifikasi dan disahkan lunas oleh petugas.';

    /**
     * Pesan penolakan bila dokumen untuk persyaratan ini tidak boleh dicatat pada booking tersebut, atau null.
     * PKS baru boleh dicatat setelah setoran pertama (pelunasan sekaligus / Termin 1) disahkan lunas.
     */
    public static function blockedMessageFor(?Booking $booking, ?string $requirementCode): ?string
    {
        if ($requirementCode !== 'REQ_PERJANJIAN_SEWA' || ! $booking || $booking->isFirstPaymentSettled()) {
            return null;
        }

        return self::PKS_BLOCKED_MESSAGE;
    }

    protected static function booted(): void
    {
        static::saving(function (BookingDocument $document): void {
            if ($document->status_verifikasi === 'not_processed') {
                return;
            }

            if ($message = static::blockedMessageFor($document->booking, $document->requirement?->kode)) {
                throw ValidationException::withMessages(['booking_requirement_id' => $message]);
            }
        });

        // Tanggal Keputusan Gubernur memulai batas 3 bulan penandatanganan PKS: setiap pencatatan/perubahan dijejak.
        static::created(function (BookingDocument $document): void {
            $document->recordKepgubAudit(null, null);
        });

        static::updated(function (BookingDocument $document): void {
            // Tanggal perjanjian PKS berubah: hitung ulang jatuh tempo termin terjadwal yang belum berkode billing.
            if ($document->wasChanged('tanggal_perjanjian') && $document->tanggal_perjanjian
                && $document->requirement?->kode === 'REQ_PERJANJIAN_SEWA'
                && $document->booking?->status === 'contract_signed') {
                app(ContractIssuanceService::class)->syncInstallmentSchedule($document->booking, $document->tanggal_perjanjian);
            }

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
