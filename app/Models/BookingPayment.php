<?php

namespace App\Models;

use App\Notifications\PaymentActionRequiredAdminNotification;
use App\Notifications\PaymentStatusChangedNotification;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

class BookingPayment extends Model
{
    use HasFactory;

    /** Peminat baru boleh meminta kode billing termin lanjutan mulai sekian hari sebelum jatuh tempo. */
    public const CODE_REQUEST_WINDOW_DAYS = 30;

    /** Status awal baris termin terjadwal (belum diminta); sama dengan default kolom. */
    public const STATUS_SCHEDULED = 'menunggu_pembayaran';

    /** Kolom sensitif yang perubahannya dicatat ke jejak audit. */
    public const AUDITED_ATTRIBUTES = [
        'termin_ke',
        'nominal_kewajiban',
        'nominal_disetor',
        'nomor_sts',
        'kode_pembayaran',
        'tanggal_bayar',
        'tanggal_jatuh_tempo',
        'file_path',
        'status_pembayaran',
        'verified_by',
        'verified_at',
        'id_registrasi_skpd',
        'tanggal_penetapan_skpd',
        'skpd_file_path',
    ];

    /** Nama aksi resmi yang dicatat pada jejak audit; diisi oleh tindakan petugas sebelum menyimpan. */
    public ?string $auditAction = null;

    public ?string $auditReason = null;

    /** Hanya tindakan resmi (koreksi/batalkan pengesahan) yang boleh mengubah setoran yang sudah lunas. */
    public bool $settlementUnlocked = false;

    protected $fillable = [
        'booking_id',
        'termin_ke',
        'tahun_ke',
        'nominal_kewajiban',
        'nominal_disetor',
        'nomor_sts',
        'kode_pembayaran',
        'kode_bayar_file_path',
        'kode_bayar_file_name',
        'nomor_surat',
        'tanggal_surat',
        'kode_diminta_at',
        'kode_diterbitkan_at',
        'tanggal_bayar',
        'tanggal_jatuh_tempo',
        'file_path',
        'file_name',
        'file_size',
        'status_pembayaran',
        'reminder_stage',
        'catatan',
        'verified_by',
        'verified_at',
        'id_registrasi_skpd',
        'tanggal_penetapan_skpd',
        'skpd_file_path',
        'skpd_file_name',
    ];

    protected $casts = [
        'termin_ke' => 'integer',
        'reminder_stage' => 'integer',
        'nominal_kewajiban' => 'decimal:2',
        'nominal_disetor' => 'decimal:2',
        'tanggal_bayar' => 'date',
        'tanggal_jatuh_tempo' => 'date',
        'tanggal_penetapan_skpd' => 'date',
        'tanggal_surat' => 'date',
        'kode_diminta_at' => 'datetime',
        'kode_diterbitkan_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::created(function (BookingPayment $payment) {
            $payment->recordAudit('dibuat', [], $payment->only(self::AUDITED_ATTRIBUTES));
            $payment->sendStatusNotifications();
        });

        static::updating(function (BookingPayment $payment) {
            $lockedChange = $payment->getOriginal('status_pembayaran') === 'lunas'
                && ($payment->isDirty('status_pembayaran') || $payment->isDirty('nominal_disetor'));

            if ($lockedChange && ! $payment->settlementUnlocked) {
                throw new \LogicException('Setoran yang sudah disahkan lunas hanya dapat diubah lewat tindakan Koreksi / Batalkan Pengesahan.');
            }
        });

        static::updated(function (BookingPayment $payment) {
            $changed = array_intersect_key($payment->getChanges(), array_flip(self::AUDITED_ATTRIBUTES));

            if ($changed !== []) {
                $old = array_intersect_key($payment->getOriginal(), $changed);
                $payment->recordAudit($payment->auditAction ?? 'diubah', $old, $changed);
            }

            if ($payment->wasChanged('status_pembayaran')) {
                $payment->sendStatusNotifications();
            }
        });

        static::deleted(function (BookingPayment $payment) {
            $payment->recordAudit('dihapus', $payment->only(self::AUDITED_ATTRIBUTES), []);
        });
    }

    /**
     * Kirim email sesuai status pembayaran: pemohon untuk kode terbit/lunas/ditolak, admin untuk permintaan kode/bukti bayar.
     */
    public function sendStatusNotifications(): void
    {
        $this->loadMissing('booking.asset');
        $booking = $this->booking;

        if (! $booking) {
            return;
        }

        if (in_array($this->status_pembayaran, ['kode_terbit', 'lunas', 'ditolak'], true) && filled($booking->email)) {
            Notification::route('mail', [$booking->email => $booking->nama_pemohon])
                ->notify(new PaymentStatusChangedNotification($this));
        }

        if (in_array($this->status_pembayaran, ['kode_diminta', 'pending_verifikasi'], true)) {
            $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new PaymentActionRequiredAdminNotification($this));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function recordAudit(string $action, array $old, array $new): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'auditable_type' => static::class,
            'auditable_id' => $this->getKey(),
            'booking_id' => $this->booking_id,
            'action' => $action,
            'old_values' => $old === [] ? null : $old,
            'new_values' => $new === [] ? null : $new,
            'reason' => $this->auditReason,
        ]);
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'auditable')->latest('id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function getBuktiUrlAttribute(): ?string
    {
        if (! $this->file_path) {
            return null;
        }

        if (str_starts_with($this->file_path, 'http://') || str_starts_with($this->file_path, 'https://')) {
            return $this->file_path;
        }

        return route('booking.payments.view', $this);
    }

    public function getSkpdUrlAttribute(): ?string
    {
        return $this->skpd_file_path ? route('booking.payments.skpd', $this) : null;
    }

    public function getKodeBayarFileUrlAttribute(): ?string
    {
        if (! $this->kode_bayar_file_path) {
            return null;
        }

        if (str_starts_with($this->kode_bayar_file_path, 'http://') || str_starts_with($this->kode_bayar_file_path, 'https://')) {
            return $this->kode_bayar_file_path;
        }

        return route('booking.payments.billing-code', $this);
    }

    /**
     * Jatuh tempo termin ke-n (n >= 2) skema bertahap: hari terakhir tahun sewa sebelumnya,
     * yaitu Tanggal Perjanjian PKS + (n-1) tahun - 1 hari.
     */
    public static function dueDateForTermin(Carbon $tanggalPerjanjian, int $termin): Carbon
    {
        return $tanggalPerjanjian->copy()->startOfDay()->addYearsNoOverflow($termin - 1)->subDay();
    }

    /**
     * Baris terjadwal: status awal dan kode billing belum diterbitkan (tanggal/nominalnya masih boleh dihitung ulang).
     */
    public function isScheduled(): bool
    {
        return $this->status_pembayaran === self::STATUS_SCHEDULED && ! $this->hasIssuedPaymentCode();
    }

    /**
     * Tanggal pertama kode billing boleh diminta penyewa; null bila tanpa jatuh tempo atau termin 1.
     */
    public function codeRequestOpensOn(): ?Carbon
    {
        if ((int) $this->termin_ke < 2 || ! $this->tanggal_jatuh_tempo) {
            return null;
        }

        return $this->tanggal_jatuh_tempo->copy()->startOfDay()->subDays(self::CODE_REQUEST_WINDOW_DAYS);
    }

    public function hasIssuedPaymentCode(): bool
    {
        return ! empty($this->kode_pembayaran) || ! empty($this->kode_bayar_file_path);
    }

    /**
     * Selisih hari dari hari ini ke tanggal jatuh tempo (negatif berarti terlambat).
     */
    public function getDaysUntilDueAttribute(): ?int
    {
        if (! $this->tanggal_jatuh_tempo) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->tanggal_jatuh_tempo->copy()->startOfDay(), false);
    }

    /**
     * Status urgensi jatuh tempo: lunas | overdue | warning (<=30 hari) | normal.
     */
    public function getDueUrgencyAttribute(): string
    {
        if ($this->status_pembayaran === 'lunas') {
            return 'lunas';
        }

        $days = $this->days_until_due;
        if ($days === null) {
            return 'normal';
        }

        if ($days < 0) {
            return 'overdue';
        }

        if ($days <= 30) {
            return 'warning';
        }

        return 'normal';
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status_pembayaran) {
            'lunas' => 'Lunas (Disetor Kasda)',
            'pending_verifikasi' => 'Menunggu Verifikasi Kasda',
            'ditolak' => 'Perlu Perbaikan / Ditolak',
            'kode_diminta' => 'Menunggu Kode Bayar UPTD',
            'kode_terbit' => 'Kode Bayar Terbit (Siap Dibayar)',
            default => 'Belum Dibayar',
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match ($this->status_pembayaran) {
            'lunas' => 'success',
            'pending_verifikasi', 'kode_diminta' => 'warning',
            'kode_terbit' => 'info',
            'ditolak' => 'danger',
            default => 'gray',
        };
    }
}
