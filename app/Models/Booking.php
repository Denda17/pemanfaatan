<?php

namespace App\Models;

use App\Exceptions\ApplicantRestrictedException;
use App\Notifications\ApplicantDocumentsSubmittedAdminNotification;
use App\Notifications\BookingStatusChangedNotification;
use App\Notifications\BookingSubmittedNotification;
use App\Notifications\NewBookingAdminNotification;
use App\Services\ContractIssuanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'kode_booking',
        'asset_id',
        'asset_unit_id',
        'selected_unit_ids',
        'user_id',
        'tipe_pemohon',
        'nama_pemohon',
        'nik_atau_nib',
        'nik',
        'nib',
        'npwp',
        'nik_penanggung_jawab',
        'nama_instansi',
        'jabatan_pemohon',
        'nomor_whatsapp',
        'email',
        'rencana_peruntukan',
        'luas_diminta',
        'keterangan_lokasi_sebagian',
        'durasi_sewa_tahun',
        'skema_pembayaran',
        'nilai_sewa_tahunan',
        'total_nilai_sewa',
        'nominal_disetor_pertama',
        'proposal_bisnis_path',
        'status',
        'signing_reminder_stage',
        'catatan_admin',
        'alasan_penolakan',
        'tanggal_booking',
        'tanggal_dihubungi',
        'petugas_uptd_id',
        'beauty_contest_scheduled_at',
        'beauty_contest_location',
        'beauty_contest_notes',
        'beauty_contest_status',
        'is_beauty_contest_winner',
        'beauty_contest_berita_acara_path',
    ];

    /**
     * Alasan perubahan status yang ikut dicatat pada riwayat (tidak disimpan sebagai kolom booking).
     */
    public ?string $statusChangeReason = null;

    /**
     * Kategori alasan pembatalan oleh petugas (diteruskan ke email status; tidak disimpan sebagai kolom).
     */
    public ?string $cancellationCategory = null;

    protected $casts = [
        'durasi_sewa_tahun' => 'integer',
        'signing_reminder_stage' => 'integer',
        'nilai_sewa_tahunan' => 'decimal:2',
        'total_nilai_sewa' => 'decimal:2',
        'nominal_disetor_pertama' => 'decimal:2',
        'luas_diminta' => 'decimal:2',
        'selected_unit_ids' => 'array',
        'tanggal_booking' => 'datetime',
        'tanggal_dihubungi' => 'datetime',
        'beauty_contest_scheduled_at' => 'datetime',
        'is_beauty_contest_winner' => 'boolean',
    ];

    /**
     * Status akhir negatif: pengajuan sudah ditutup dan tidak lagi masuk antrean kerja admin.
     *
     * @var array<int, string>
     */
    public const CLOSED_STATUSES = ['rejected', 'expired', 'cancelled'];

    /**
     * Kolom nilai sewa yang perubahannya dicatat pada jejak audit.
     *
     * @var array<int, string>
     */
    public const AUDITED_VALUE_ATTRIBUTES = ['nilai_sewa_tahunan', 'total_nilai_sewa', 'durasi_sewa_tahun', 'skema_pembayaran'];

    /** Sisa hari (inklusif) menjelang batas penandatanganan PKS yang dihitung "mendekati batas". */
    public const SIGNING_WARNING_DAYS = 14;

    /**
     * Transisi status yang diizinkan bagi petugas (admin). Perpindahan ke 'beauty_contest' dan penetapan
     * pemenang dilakukan sistem/aksi khusus, bukan lewat pemilih status manual.
     *
     * @var array<string, array<int, string>>
     */
    public const ADMIN_STATUS_TRANSITIONS = [
        'pending' => ['document_review', 'rejected', 'expired'],
        'document_review' => ['field_survey', 'rejected', 'expired'],
        'beauty_contest' => ['rejected'],
        'field_survey' => ['document_review', 'negotiation', 'rejected'],
        'negotiation' => ['field_survey', 'governor_approval', 'rejected'],
        'governor_approval' => ['negotiation', 'approved', 'rejected'],
        'approved' => ['contract_signed', 'rejected'],
        'contract_signed' => [],
        'rejected' => [],
        'expired' => [],
        'cancelled' => [],
    ];

    /**
     * Status tujuan yang boleh dipilih petugas dari status saat ini.
     *
     * @return array<int, string>
     */
    public function allowedAdminStatusTargets(): array
    {
        return self::ADMIN_STATUS_TRANSITIONS[$this->getOriginal('status') ?? $this->status] ?? [];
    }

    public function canAdminTransitionTo(string $newStatus): bool
    {
        $current = $this->getOriginal('status') ?? $this->status;

        return $newStatus === $current || in_array($newStatus, $this->allowedAdminStatusTargets(), true);
    }

    protected static function booted()
    {
        static::saving(function (Booking $booking) {
            $primaryId = $booking->tipe_pemohon === 'badan_usaha' ? $booking->nib : $booking->nik;

            if (filled($primaryId)) {
                $booking->nik_atau_nib = $primaryId;
            }
        });

        // Gerbang jendela 5 hari kerja di model agar seluruh jalur ubah status terblokir.
        static::updating(function (Booking $booking) {
            if ($booking->isDirty('status') && ($skipReason = $booking->skippedNegotiationReason((string) $booking->status))) {
                throw ValidationException::withMessages(['status' => $skipReason]);
            }

            if ($booking->isDirty('status') && ($reason = $booking->submissionWindowBlockReason((string) $booking->status))) {
                throw ValidationException::withMessages(['status' => $reason]);
            }
        });

        static::creating(function ($booking) {
            // Pemohon pada Daftar Pembatasan Pemohon (aktif) untuk aset ini tidak boleh membuat pengajuan baru.
            if ($booking->asset_id && ApplicantRestriction::blocking((int) $booking->asset_id, $booking->only(array_keys(self::IDENTITY_FIELDS)))) {
                throw ApplicantRestrictedException::withMessages(['restriction' => ApplicantRestriction::ADMIN_BLOCK_MESSAGE]);
            }

            if (empty($booking->kode_booking)) {
                $prefix = 'BK-'.now()->format('Ym').'-';
                $latest = static::where('kode_booking', 'like', $prefix.'%')
                    ->orderBy('kode_booking', 'desc')
                    ->first();

                $lastNumber = 0;
                if ($latest && preg_match('/'.preg_quote($prefix, '/').'(\d+)/', $latest->kode_booking, $matches)) {
                    $lastNumber = (int) $matches[1];
                }

                $nextNumber = $lastNumber + 1;
                $booking->kode_booking = $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
            }
        });

        static::saved(function ($booking) {
            if ($booking->wasChanged(['nilai_sewa_tahunan', 'total_nilai_sewa'])) {
                $booking->syncFirstTerminAmount();
            }

            if ($booking->wasChanged('status')) {
                $booking->syncUnitStatuses();
                $booking->asset?->syncBookingStatus();

                if (in_array($booking->status, self::CLOSED_STATUSES, true)) {
                    $booking->documents()
                        ->where('status_verifikasi', 'pending')
                        ->update(['status_verifikasi' => 'not_processed']);
                }

                if ($booking->status === 'contract_signed') {
                    app(ContractIssuanceService::class)->issueFromBooking($booking);
                }
            }
        });

        static::created(function ($booking) {
            $booking->recordStatusHistory(null, $booking->status);
            $booking->notifyApplicantAndAdmins();
        });

        static::updated(function ($booking) {
            $valueChanges = array_intersect_key($booking->getChanges(), array_flip(self::AUDITED_VALUE_ATTRIBUTES));

            if ($valueChanges !== []) {
                AuditLog::create([
                    'user_id' => Auth::id(),
                    'auditable_type' => static::class,
                    'auditable_id' => $booking->getKey(),
                    'booking_id' => $booking->getKey(),
                    'action' => 'nilai_sewa_diubah',
                    'old_values' => array_intersect_key($booking->getOriginal(), $valueChanges),
                    'new_values' => $valueChanges,
                ]);
            }

            if ($booking->wasChanged('status')) {
                $booking->recordStatusHistory($booking->getOriginal('status'), $booking->status);
            }

            if ($booking->wasChanged('status') && filled($booking->email)) {
                Notification::route('mail', [$booking->email => $booking->nama_pemohon])
                    ->notify(new BookingStatusChangedNotification($booking));
            }

            // Peserta seleksi gugur (dibatalkan/ditolak/kedaluwarsa) di luar penetapan pemenang: bila tinggal satu, lanjutkan tanpa seleksi.
            if ($booking->wasChanged('status')
                && $booking->getOriginal('status') === 'beauty_contest'
                && in_array($booking->status, self::CLOSED_STATUSES, true)
                && $booking->beauty_contest_status !== 'completed') {
                $booking->advanceSoleBeautyContestParticipant();
            }
        });

        static::deleted(function ($booking) {
            $booking->syncUnitStatuses();
            $booking->asset?->syncBookingStatus();
        });
    }

    /**
     * Buat booking dengan kode unik. Bila kode bentrok (permintaan bersamaan), coba ulang dengan kode baru.
     * Setiap percobaan memakai transaksi bersarang (savepoint) agar transaksi luar tetap valid di PostgreSQL.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createWithUniqueCode(array $attributes, int $maxAttempts = 15): self
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => static::create($attributes));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= $maxAttempts || ! str_contains($e->getMessage(), 'kode_booking')) {
                    throw $e;
                }

                usleep(random_int(5_000, 40_000));
            }
        }
    }

    /**
     * Kirim konfirmasi ke pemohon dan pemberitahuan permohonan baru ke admin aktif.
     */
    public function notifyApplicantAndAdmins(): void
    {
        if (filled($this->email)) {
            Notification::route('mail', [$this->email => $this->nama_pemohon])
                ->notify(new BookingSubmittedNotification($this));
        }

        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, new NewBookingAdminNotification($this));
        }
    }

    /**
     * Beri tahu petugas aktif bahwa pemohon melengkapi atau memperbaiki berkas (menunggu verifikasi).
     */
    public function notifyAdminsDocumentsSubmitted(string $summary): void
    {
        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, new ApplicantDocumentsSubmittedAdminNotification($this, $summary));
        }
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(BookingStatusHistory::class)->latest('id');
    }

    /**
     * Catat perubahan status beserta pelaku dan alasannya (audit trail).
     */
    public function recordStatusHistory(?string $from, string $to): void
    {
        $actor = Auth::user();

        BookingStatusHistory::create([
            'booking_id' => $this->id,
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $actor?->id,
            'source' => $actor === null ? 'sistem' : ($actor->isAdmin() ? 'petugas' : 'pemohon'),
            'reason' => $this->statusChangeReason,
        ]);

        $this->statusChangeReason = null;
    }

    /**
     * Permohonan aktif lain yang bersinggungan dengan objek/unit permohonan ini.
     */
    private function overlappingActiveBookings(): Builder
    {
        $unitIds = collect($this->selected_unit_ids ?? [])->map(fn ($id) => (int) $id)->all();

        $query = static::query()
            ->where('asset_id', $this->asset_id)
            ->where('id', '!=', $this->id)
            ->whereNotIn('status', ['rejected', 'expired', 'cancelled']);

        if (! empty($unitIds)) {
            $query->where(function ($q) use ($unitIds) {
                $q->whereIn('asset_unit_id', $unitIds);
                foreach ($unitIds as $uid) {
                    $q->orWhereJsonContains('selected_unit_ids', $uid)
                        ->orWhereJsonContains('selected_unit_ids', (string) $uid);
                }
            });
        }

        return $query;
    }

    /**
     * Alasan permohonan yang ditolak belum boleh dipulihkan, atau null bila boleh.
     */
    public function restoreBlockReason(): ?string
    {
        if ($this->status !== 'rejected') {
            return 'Hanya permohonan berstatus Ditolak yang dapat dipulihkan.';
        }

        if ($this->beauty_contest_status === 'completed' && ! $this->is_beauty_contest_winner) {
            return 'Permohonan ini tidak terpilih dalam seleksi beauty contest dan tidak dapat dipulihkan.';
        }

        $asset = $this->asset;
        if (! $asset || $asset->status_ketersediaan === 'tersewa') {
            return 'Objek ini sedang dalam masa sewa aktif.';
        }

        if ($asset->isMultiUnit()) {
            foreach ($this->selected_units as $unit) {
                if ($unit->status_ketersediaan === 'tersewa') {
                    return "Unit {$unit->nomor_unit} telah berstatus tersewa aktif.";
                }
                if ($unit->isBookingClosed()) {
                    return "Masa pendaftaran minat untuk Unit {$unit->nomor_unit} telah berakhir.";
                }
            }
        } elseif ($asset->isBookingClosed()) {
            return 'Batas waktu pendaftaran minat (5 hari kerja) untuk objek ini telah ditutup.';
        }

        $others = $this->overlappingActiveBookings()->get();

        if ($others->contains(fn (Booking $b) => $b->is_beauty_contest_winner || in_array($b->status, ['beauty_contest', 'field_survey', 'negotiation', 'governor_approval', 'approved', 'contract_signed'], true))) {
            return 'Pemohon lain pada objek ini sudah masuk tahap seleksi/persetujuan, sehingga permohonan ini tidak dapat dipulihkan.';
        }

        $sameApplicant = $others->first(fn (Booking $b) => ($this->user_id && $b->user_id === $this->user_id)
            || (filled($this->email) && $b->email === $this->email));
        if ($sameApplicant) {
            return "Pemohon telah memiliki pengajuan aktif lain pada objek ini ({$sameApplicant->kode_booking}).";
        }

        return null;
    }

    /**
     * Pulihkan permohonan yang ditolak ke tahap verifikasi berkas dengan alasan tercatat.
     *
     * Hanya Kepala UPTD yang berwenang memulihkan penolakan.
     *
     * @throws \DomainException bila pemulihan tidak diizinkan
     */
    public function restoreFromRejection(User $actor, string $reason): void
    {
        if (! $actor->isKepalaUptd()) {
            throw new \DomainException('Hanya Kepala UPTD yang berwenang memulihkan permohonan yang ditolak.');
        }

        DB::transaction(function () use ($reason) {
            // Urutan kunci: aset, unit (terurut), lalu booking.
            $asset = Asset::whereKey($this->asset_id)->lockForUpdate()->firstOrFail();
            $unitIds = collect($this->selected_unit_ids ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $units = ! empty($unitIds)
                ? AssetUnit::where('asset_id', $asset->id)->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get()
                : collect();

            $this->refresh();

            if ($blocked = $this->restoreBlockReason()) {
                throw new \DomainException($blocked);
            }

            // Jendela minat yang sempat ditutup (tidak ada peminat aktif) dibuka kembali dengan hitung mundur baru.
            if ($asset->isMultiUnit()) {
                foreach ($units as $unit) {
                    if ($unit->status_ketersediaan === 'tersedia' || ! $unit->booking_deadline_at) {
                        $unit->startBookingCountdown();
                    }
                }
            } elseif ($asset->status_ketersediaan === 'tersedia' || ! $asset->booking_deadline_at) {
                $openedAt = now();
                $asset->update([
                    'status_ketersediaan' => 'proses_booking',
                    'booking_opened_at' => $asset->booking_opened_at ?? $openedAt,
                    'booking_deadline_at' => Asset::calculateBookingDeadline($openedAt),
                ]);
            }

            $this->statusChangeReason = $reason;
            $this->update([
                'status' => 'document_review',
                'alasan_penolakan' => null,
                'catatan_admin' => trim(($this->catatan_admin ? $this->catatan_admin."\n" : '').now()->format('d/m/Y H:i').': Permohonan dipulihkan. Alasan: '.$reason),
            ]);
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function assetUnit(): BelongsTo
    {
        return $this->belongsTo(AssetUnit::class, 'asset_unit_id');
    }

    public function getSelectedUnitsAttribute()
    {
        if (! empty($this->selected_unit_ids) && is_array($this->selected_unit_ids)) {
            return AssetUnit::whereIn('id', $this->selected_unit_ids)->get();
        }

        if ($this->asset_unit_id) {
            $unit = $this->assetUnit;

            return $unit ? collect([$unit]) : collect();
        }

        return collect();
    }

    public function getUnitNamesTextAttribute(): string
    {
        $units = $this->selected_units;
        if ($units->isNotEmpty()) {
            return $units->pluck('nomor_unit')->map(fn ($num) => 'Blok '.$num)->join(', ');
        }

        return 'Seluruh Objek';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function petugasUptd(): BelongsTo
    {
        return $this->belongsTo(User::class, 'petugas_uptd_id');
    }

    public function contract(): HasOne
    {
        return $this->hasOne(AssetPemanfaatan::class);
    }

    /**
     * Pengajuan yang belum ditutup (belum ditolak, kedaluwarsa, atau dibatalkan).
     */
    public function scopeStillOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::CLOSED_STATUSES);
    }

    /**
     * Ekspresi SQL (PostgreSQL) tanggal batas penandatanganan PKS per booking: tanggal Keputusan Gubernur
     * (dokumen dipilih dengan urutan yang sama seperti kepgubDocument()) + 3 bulan. Interval bulan PostgreSQL
     * memangkas ke akhir bulan, identik dengan addMonthsNoOverflow(). Hasil bertipe timestamp pada 00:00;
     * batas berlaku sampai akhir hari tersebut.
     */
    private static function signingDeadlineSql(): string
    {
        return "((select d.tanggal_dokumen from booking_documents d
            join booking_requirements r on r.id = d.booking_requirement_id
            where d.booking_id = bookings.id and r.kode = 'REQ_KEPUTUSAN_GUBERNUR'
            order by case when d.status_verifikasi = 'verified' then 0 else 1 end, d.tanggal_dokumen desc, d.id desc
            limit 1) + interval '3 months')";
    }

    /**
     * Pengajuan yang batas 3 bulan penandatanganan PKS-nya sudah terlewat (belum ditutup dan belum PKS ditandatangani).
     * Konsisten dengan isSigningDeadlineLapsed().
     */
    public function scopeSigningDeadlineLapsed(Builder $query): Builder
    {
        return $query->stillOpen()
            ->where('status', '!=', 'contract_signed')
            ->whereRaw(self::signingDeadlineSql().' < ?::date', [now()->toDateString()]);
    }

    /**
     * Pengajuan yang belum melewati batas penandatanganan PKS tetapi sisa waktunya <= SIGNING_WARNING_DAYS hari.
     */
    public function scopeSigningDeadlineApproaching(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query->stillOpen()
            ->where('status', '!=', 'contract_signed')
            ->whereRaw(self::signingDeadlineSql().' >= ?::date', [$today])
            ->whereRaw(self::signingDeadlineSql().' < (?::date + ?::int + 1)', [$today, self::SIGNING_WARNING_DAYS]);
    }

    /**
     * Booking yang masa sewanya sudah berakhir (PKS terbit, kontraknya berstatus selesai) bukan lagi
     * permohonan aktif: tidak menahan status aset/unit dan tidak menghalangi pengajuan baru.
     */
    public function scopeLeaseNotEnded(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $ended) => $ended
            ->where('status', 'contract_signed')
            ->whereHas('contract', fn (Builder $lease) => $lease->where('status_perpanjangan', 'selesai')));
    }

    public function documents(): HasMany
    {
        return $this->hasMany(BookingDocument::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class)->latest('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BookingPayment::class)->orderBy('termin_ke');
    }

    public function getWhatsappUrlAttribute(): string
    {
        $phone = preg_replace('/[^0-9]/', '', $this->nomor_whatsapp);
        if (str_starts_with($phone, '0')) {
            $phone = '62'.substr($phone, 1);
        }

        $assetName = $this->asset?->nama_objek ?? 'Aset BMD';
        $message = rawurlencode(
            "Halo Bapak/Ibu {$this->nama_pemohon},\n\n".
            "Kami dari UPTD Pengamanan dan Pemanfaatan Aset Pemprov Jawa Barat menindaklanjuti permohonan booking pemanfaatan aset:\n".
            "*{$assetName}* (Kode Booking: {$this->kode_booking}).\n\n".
            'Apakah berkas persyaratan sewa sudah dapat dikoordinasikan untuk proses verifikasi lebih lanjut? Terima kasih.'
        );

        return "https://wa.me/{$phone}?text={$message}";
    }

    public function getBeautyContestWhatsappUrlAttribute(): string
    {
        $phone = preg_replace('/[^0-9]/', '', $this->nomor_whatsapp);
        if (str_starts_with($phone, '0')) {
            $phone = '62'.substr($phone, 1);
        }

        $assetName = $this->asset?->nama_objek ?? 'Aset BMD';
        $schedule = $this->formatted_beauty_contest_schedule ?? 'Akan diinformasikan lebih lanjut';
        $location = $this->beauty_contest_location ?? 'Kantor UPTD Pengamanan & Pemanfaatan Aset';
        $notes = $this->beauty_contest_notes ? "\nCatatan: {$this->beauty_contest_notes}" : '';

        $message = rawurlencode(
            "Yth. Bapak/Ibu {$this->nama_pemohon},\n\n".
            "Sehubungan dengan permohonan sewa BMD *{$assetName}* (Kode: {$this->kode_booking}), kami menginformasikan bahwa berkas persyaratan Anda telah LENGKAP.\n\n".
            "Karena terdapat lebih dari satu peminat yang memenuhi syarat, UPTD Pengamanan & Pemanfaatan Aset BPKAD Jabar mengundang Anda untuk menghadiri sesi Seleksi Pemaparan Rencana Usaha (*Beauty Contest*):\n\n".
            "📅 Waktu: {$schedule}\n".
            "📍 Tempat/Tautan: {$location}{$notes}\n\n".
            'Mohon konfirmasi kehadiran Anda dengan membalas pesan ini. Terima kasih.'
        );

        return "https://wa.me/{$phone}?text={$message}";
    }

    public function getFormattedBeautyContestScheduleAttribute(): ?string
    {
        return $this->beauty_contest_scheduled_at?->locale('id')->translatedFormat('l, d F Y \p\u\k\u\l H:i').' WIB';
    }

    public function isBeautyContestScheduled(): bool
    {
        return $this->beauty_contest_scheduled_at !== null;
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'pending' => 'Menunggu Tindak Lanjut',
            'contacted' => 'Dihubungi via WA (arsip)',
            'document_review' => 'Verifikasi Berkas',
            'beauty_contest' => 'Tahap Beauty Contest',
            'field_survey' => 'Survei & Penilaian',
            'negotiation' => 'Negosiasi',
            'governor_approval' => 'Proses Persetujuan Gubernur',
            'approved' => 'Disetujui Gubernur',
            'contract_signed' => 'PKS Terbit (Selesai)',
            'rejected' => 'Ditolak / Batal',
            'expired' => 'Gugur / Kedaluwarsa',
            'cancelled' => 'Dibatalkan',
            default => ucfirst($this->status),
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match ($this->status) {
            'pending' => 'warning',
            'contacted' => 'info',
            'document_review' => 'primary',
            'beauty_contest' => 'purple',
            'field_survey' => 'indigo',
            'negotiation' => 'warning',
            'governor_approval' => 'info',
            'approved' => 'success',
            'contract_signed' => 'success',
            'rejected' => 'danger',
            'expired' => 'danger',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public function getSkemaPembayaranLabelAttribute(): string
    {
        return match ($this->skema_pembayaran) {
            'bertahap' => 'Pembayaran Bertahap (Termin Tahunan)',
            'sekaligus' => 'Dibayar Full Sekaligus',
            default => ucfirst($this->skema_pembayaran ?? 'Sekaligus'),
        };
    }

    public function getTipePemohonLabelAttribute(): string
    {
        return match ($this->tipe_pemohon) {
            'badan_usaha' => 'Badan Usaha / Badan Hukum',
            default => 'Perorangan / Pribadi',
        };
    }

    public function isBadanUsaha(): bool
    {
        return $this->tipe_pemohon === 'badan_usaha';
    }

    /**
     * Cek apakah booking ini dimiliki oleh user tertentu (atau admin).
     */
    public function isOwnedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isAdmin() || $this->isApplicant($user);
    }

    /**
     * Apakah pengguna adalah pemohon (pemilik) permohonan ini, tanpa memandang peran admin.
     */
    public function isApplicant(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->user_id !== null) {
            return (int) $this->user_id === (int) $user->id;
        }

        return ! empty($this->email) && strtolower($this->email) === strtolower($user->email);
    }

    /**
     * Dapatkan daftar kode persyaratan yang wajib dipenuhi bagi booking ini.
     */
    public function getRequiredRequirementCodes(): array
    {
        $codes = [
            'REQ_SURAT_PERMOHONAN',
            'REQ_SURAT_PERNYATAAN',
            'REQ_KTP',
            'REQ_NPWP',
        ];

        if ($this->isBadanUsaha()) {
            $codes[] = 'REQ_SURAT_BADAN_HUKUM';
            $codes[] = 'REQ_NIB';
            $codes[] = 'REQ_AKTA_PENDIRIAN';
        }

        if ($this->durasi_sewa_tahun > 5) {
            $codes[] = 'REQ_PROPOSAL';
        }

        return $codes;
    }

    /**
     * Dapatkan daftar kode persyaratan yang relevan bagi pemohon ini.
     */
    public function getApplicableRequirementCodes(): array
    {
        $codes = [
            'REQ_SURAT_PERMOHONAN',
            'REQ_SURAT_PERNYATAAN',
            'REQ_KTP',
            'REQ_NPWP',
            'REQ_NIB',
            'REQ_PROPOSAL',
        ];

        if ($this->isBadanUsaha()) {
            $codes[] = 'REQ_SURAT_BADAN_HUKUM';
            $codes[] = 'REQ_AKTA_PENDIRIAN';
        }

        return $codes;
    }

    /**
     * Hitung statistik kelengkapan berkas wajib pemohon.
     * Mengembalikan array dengan persentase kelengkapan berkas sebagai patokan user.
     */
    public function getCompletenessStats(): array
    {
        $requiredCodes = $this->getRequiredRequirementCodes();
        $totalWajib = count($requiredCodes);

        if ($totalWajib === 0) {
            return [
                'total_wajib' => 0,
                'total_terunggah' => 0,
                'persentase' => 100,
                'is_complete' => true,
                'total_terverifikasi' => 0,
            ];
        }

        // Ambil dokumen booking yang sudah diunggah dan termasuk dalam syarat wajib
        $docs = $this->documents()->with('requirement')->get();
        $uploadedCodes = $docs->filter(function ($doc) use ($requiredCodes) {
            return ! empty($doc->file_path)
                && $doc->requirement
                && in_array($doc->requirement->kode, $requiredCodes);
        })->pluck('requirement.kode')->unique();

        $totalTerunggah = $uploadedCodes->count();
        $persentase = (int) round(($totalTerunggah / $totalWajib) * 100);
        $persentase = min(100, max(0, $persentase));

        $totalTerverifikasi = $docs->filter(fn ($doc) => $doc->status_verifikasi === 'verified')->count();

        return [
            'total_wajib' => $totalWajib,
            'total_terunggah' => $totalTerunggah,
            'persentase' => $persentase,
            'is_complete' => ($totalTerunggah >= $totalWajib),
            'total_terverifikasi' => $totalTerverifikasi,
        ];
    }

    /**
     * Accessor persentase kelengkapan berkas.
     */
    public function getCompletenessPercentageAttribute(): int
    {
        return $this->getCompletenessStats()['persentase'];
    }

    public function getProposalBisnisUrlAttribute(): ?string
    {
        if (! $this->proposal_bisnis_path) {
            return null;
        }

        return route('booking.proposal.view', $this);
    }

    /**
     * Buang semua karakter non-angka (titik, spasi, strip); kosong menjadi null.
     */
    public static function digitsOnly(mixed $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return $digits === '' || $digits === null ? null : $digits;
    }

    /**
     * Label dan panjang digit identitas pemohon: NIK 16, NIB 13, NPWP 15 atau 16 (format lama dan baru).
     */
    public const IDENTITY_FIELDS = [
        'nik' => ['label' => 'NIK pemohon', 'lengths' => [16]],
        'nib' => ['label' => 'NIB perusahaan', 'lengths' => [13]],
        'npwp' => ['label' => 'NPWP perusahaan', 'lengths' => [15, 16]],
        'nik_penanggung_jawab' => ['label' => 'NIK penanggung jawab', 'lengths' => [16]],
    ];

    /**
     * Kolom identitas wajib menurut tipe pemohon.
     *
     * @return array<int, string>
     */
    public static function requiredIdentityFields(?string $tipePemohon): array
    {
        return $tipePemohon === 'badan_usaha' ? ['nib', 'npwp', 'nik_penanggung_jawab'] : ['nik'];
    }

    /**
     * Aturan panjang untuk satu kolom identitas; nilai dinormalisasi (angka saja) sebelum dicek.
     */
    public static function identityLengthRule(string $field): \Closure
    {
        $meta = self::IDENTITY_FIELDS[$field];

        return function (string $attribute, mixed $value, \Closure $fail) use ($meta): void {
            $digits = self::digitsOnly($value);

            if ($digits !== null && ! in_array(strlen($digits), $meta['lengths'], true)) {
                $fail(ucfirst($meta['label']).' harus terdiri dari '.implode(' atau ', $meta['lengths']).' digit angka.');
            }
        };
    }

    /**
     * Pesan error "wajib diisi" per kolom identitas.
     *
     * @return array<string, string>
     */
    public static function identityRequiredMessages(): array
    {
        $messages = [];

        foreach (self::IDENTITY_FIELDS as $field => $meta) {
            $messages[$field.'.required'] = ucfirst($meta['label']).' wajib diisi ('.implode(' atau ', $meta['lengths']).' digit).';
        }

        return $messages;
    }

    public static function maskDigits(?string $value): string
    {
        if (empty($value)) {
            return '-';
        }

        $clean = trim($value);
        $len = strlen($clean);

        if ($len >= 12) {
            return substr($clean, 0, 4).' •••• •••• '.substr($clean, -4);
        }

        return $len >= 6 ? substr($clean, 0, 2).' •••• '.substr($clean, -2) : '••••';
    }

    public function getMaskedNikAttribute(): string
    {
        return self::maskDigits($this->nik);
    }

    public function getMaskedNibAttribute(): string
    {
        return self::maskDigits($this->nib);
    }

    public function getMaskedNpwpAttribute(): string
    {
        return self::maskDigits($this->npwp);
    }

    public function getMaskedNikPenanggungJawabAttribute(): string
    {
        return self::maskDigits($this->nik_penanggung_jawab);
    }

    /**
     * Tampilan tersamar (masking) NIK/NIB untuk pelindungan data pribadi (UU PDP).
     */
    public function getMaskedNikAtauNibAttribute(): string
    {
        if (empty($this->nik_atau_nib)) {
            return '-';
        }

        $clean = trim((string) $this->nik_atau_nib);
        $len = strlen($clean);

        if ($len >= 12) {
            return substr($clean, 0, 4).' •••• •••• '.substr($clean, -4);
        }

        if ($len >= 6) {
            return substr($clean, 0, 2).' •••• '.substr($clean, -2);
        }

        return '••••';
    }

    /**
     * Hitung batas waktu booking 5 hari kerja presisi (Senin s.d. Jumat pkl 23:59:59).
     */
    public static function calculateBookingDeadline(?\DateTimeInterface $from = null): Carbon
    {
        return Asset::calculateBookingDeadline($from);
    }

    /**
     * Dapatkan tanggal deadline permohonan booking ini.
     */
    public function getDeadlineAtAttribute(): ?Carbon
    {
        if ($this->asset?->isMultiUnit()) {
            $units = $this->selected_units;
            if ($units->isNotEmpty()) {
                $unitDeadlines = $units->pluck('booking_deadline_at')->filter();
                if ($unitDeadlines->isNotEmpty()) {
                    return $unitDeadlines->min();
                }
            }
            if ($this->assetUnit?->booking_deadline_at) {
                return $this->assetUnit->booking_deadline_at;
            }
        }

        return $this->asset?->booking_deadline_at;
    }

    /**
     * Format tanggal deadline dalam bahasa Indonesia.
     */
    public function getFormattedDeadlineAttribute(): ?string
    {
        return $this->deadline_at?->locale('id')->translatedFormat('l, d F Y \p\u\k\u\l H:i').' WIB';
    }

    /**
     * Sisa waktu batas akhir permohonan (humanized).
     */
    public function getRemainingTimeAttribute(): ?string
    {
        $deadline = $this->deadline_at;
        if (! $deadline || now()->gt($deadline)) {
            return null;
        }

        $totalSeconds = (int) now()->diffInSeconds($deadline);
        $days = (int) floor($totalSeconds / 86400);
        $hours = (int) floor(($totalSeconds % 86400) / 3600);
        $minutes = (int) floor(($totalSeconds % 3600) / 60);

        if ($days > 0) {
            return "{$days} hari {$hours} jam {$minutes} menit";
        }
        if ($hours > 0) {
            return "{$hours} jam {$minutes} menit";
        }

        return "{$minutes} menit";
    }

    /**
     * Cek apakah masa tenggang 5 hari kerja untuk melengkapi berkas sudah kedaluwarsa.
     */
    public function isExpired(): bool
    {
        if ($this->status === 'expired') {
            return true;
        }

        if (in_array($this->status, ['rejected', 'cancelled'], true)) {
            return false;
        }

        // Jika seluruh berkas wajib sudah lengkap diunggah, tidak dianggap expired
        if ($this->getCompletenessStats()['is_complete']) {
            return false;
        }

        $deadline = $this->deadline_at;
        if (! $deadline) {
            return false;
        }

        return now()->gt($deadline);
    }

    /**
     * Dapatkan langkah progres linimasa aktif (1 sampai 7).
     *
     * 1 Pengajuan, 2 Input & Verifikasi Berkas, 3 Survei & Penilaian, 4 Persetujuan Gubernur,
     * 5 Pembayaran Uang Sewa (tahap turunan setelah Keputusan Gubernur terbit), 6 Penandatanganan PKS.
     */
    public function getStatusStepAttribute(): int
    {
        return match ($this->status) {
            'contract_signed' => 7,
            'approved' => $this->isFirstPaymentSettled() ? 7 : 6,
            'governor_approval' => 5,
            'negotiation' => 4,
            'field_survey' => 3,
            'document_review', 'beauty_contest' => 2,
            default => 1,
        };
    }

    /**
     * Langkah linimasa portal pemohon (satu sumber kebenaran untuk halaman status dan daftar pengajuan).
     *
     * @return array<int, array{step: int, title: string, desc: string, completed: bool, active: bool, note: ?string}>
     */
    public function timelineSteps(): array
    {
        $negative = in_array($this->status, ['rejected', 'expired', 'cancelled'], true);
        $current = $this->status_step;
        $signed = $this->status === 'contract_signed';
        // Catatan tanggal hanya ditampilkan setelah Keputusan Gubernur terverifikasi (status approved ke atas),
        // supaya tanggal yang belum diverifikasi tidak sampai ke pemohon.
        $approvedOrLater = in_array($this->status, ['approved', 'contract_signed'], true);
        $kepgubDate = $approvedOrLater ? $this->kepgubDate() : null;
        $deadline = $this->status === 'approved' ? $this->signingDeadline() : null;
        $deadlineText = $deadline ? $deadline->locale('id')->translatedFormat('j F Y') : null;

        $definitions = [
            1 => [
                'title' => 'Pengajuan Booking',
                'desc' => 'Peminat mengisi formulir pengajuan minat sewa melalui aplikasi',
                'note' => null,
            ],
            2 => [
                'title' => $this->status === 'beauty_contest' ? 'Seleksi Beauty Contest' : ($this->is_beauty_contest_winner ? 'Pemenang Seleksi & Verifikasi' : 'Input & Verifikasi Berkas'),
                'desc' => $this->status === 'beauty_contest'
                    ? 'UPTD menyelenggarakan seleksi pemaparan rencana usaha bagi beberapa peminat lengkap'
                    : ($this->is_beauty_contest_winner
                        ? 'Mitra terpilih melanjutkan ke penetapan berita acara negosiasi dan fasilitasi Kepgub'
                        : 'Admin UPTD menginput & memverifikasi dokumen persyaratan (KTP/NIB, Proposal, dll)'),
                'note' => null,
            ],
            3 => [
                'title' => 'Survey Lapangan & Penilaian',
                'desc' => 'Peninjauan fisik lokasi aset dan penetapan besaran tarif sewa sesuai regulasi',
                'note' => null,
            ],
            4 => [
                'title' => 'Negosiasi',
                'desc' => 'UPTD dan peminat menegosiasikan besaran sewa dan ketentuan perjanjian; hasilnya dituangkan dalam Berita Acara Negosiasi',
                'note' => null,
            ],
            5 => [
                'title' => 'Persetujuan Gubernur',
                'desc' => 'UPTD memproses fasilitasi Keputusan Gubernur melalui Biro Hukum & HAM Setda Provinsi Jawa Barat',
                'note' => $kepgubDate ? 'Keputusan Gubernur ditandatangani '.$kepgubDate->locale('id')->translatedFormat('j F Y') : null,
            ],
            6 => [
                'title' => 'Pembayaran Uang Sewa',
                'desc' => 'Minta kode billing terlebih dahulu, lalu setor ke Kas Umum Daerah dan unggah bukti setor, sebelum penandatanganan PKS',
                'note' => $deadlineText ? 'Lunasi dan tandatangani PKS sebelum '.$deadlineText : null,
            ],
            7 => [
                'title' => 'Penandatanganan PKS & Sewa Aktif',
                'desc' => 'Penandatanganan Perjanjian Kerjasama Sewa setelah uang sewa dinyatakan lunas',
                'note' => $this->status === 'approved' && $this->isSigningDeadlineLapsed() ? 'Batas 3 bulan sejak Keputusan Gubernur terlampaui; hubungi petugas UPTD.' : null,
            ],
        ];

        $steps = [];
        foreach ($definitions as $number => $definition) {
            $steps[] = $definition + [
                'step' => $number,
                'completed' => $number === 1 || (! $negative && ($signed || $number < $current)),
                'active' => ! $negative && $number === $current,
            ];
        }

        return $steps;
    }

    /**
     * Dokumen Keputusan Gubernur (hasil tahap Persetujuan Gubernur).
     */
    /**
     * Dokumen PKS yang telah terverifikasi (tanggal penandatanganan terbaru bila lebih dari satu).
     */
    public function pksDocument(): ?BookingDocument
    {
        return $this->documents()
            ->where('status_verifikasi', 'verified')
            ->whereHas('requirement', fn (Builder $q) => $q->where('kode', 'REQ_PERJANJIAN_SEWA'))
            ->orderByDesc('tanggal_dokumen')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Keputusan Gubernur sudah terunggah dan terverifikasi, tetapi status pengajuan belum dipindah ke "Disetujui Gubernur".
     * Selama itu peminat belum dapat meminta kode billing dan belum melihat batas waktu pembayaran.
     */
    public function awaitsApprovalStatusChange(): bool
    {
        if ($this->status !== 'governor_approval') {
            return false;
        }

        $kepgub = $this->kepgubDocument();

        return $kepgub !== null && $kepgub->status_verifikasi === 'verified' && $kepgub->tanggal_dokumen !== null;
    }

    public const APPROVAL_STATUS_HINT = 'Keputusan Gubernur sudah terverifikasi, tetapi status pengajuan masih "Persetujuan Gubernur". Ubah status ke "Disetujui Gubernur" agar peminat dapat meminta kode billing dan melihat batas waktu pembayaran.';

    public function kepgubDocument(): ?BookingDocument
    {
        // Bila ada lebih dari satu (mis. Kepgub baru setelah yang lama lewat batas): yang terverifikasi
        // lebih dulu, lalu tanggal penandatanganan terbaru.
        return $this->documents()
            ->whereHas('requirement', fn (Builder $q) => $q->where('kode', 'REQ_KEPUTUSAN_GUBERNUR'))
            ->orderByRaw("CASE WHEN status_verifikasi = 'verified' THEN 0 ELSE 1 END")
            ->orderByDesc('tanggal_dokumen')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Tanggal penandatanganan Keputusan Gubernur, diinput petugas (bukan tanggal unggah).
     */
    public function kepgubDate(): ?Carbon
    {
        return $this->kepgubDocument()?->tanggal_dokumen;
    }

    /**
     * Batas penandatanganan PKS: 3 bulan sejak persetujuan terbit (Permendagri 19/2016 jo. 7/2024, Pasal 129 ayat 5).
     */
    public function signingDeadline(): ?Carbon
    {
        return $this->kepgubDate()?->copy()->addMonthsNoOverflow(3)->endOfDay();
    }

    /**
     * Faktor penyesuaian sewa bila dibayar per tahun (bertahap), menurut lama sewa dalam tahun.
     * Pembayaran sekaligus untuk seluruh jangka waktu selalu 100%.
     *
     * @var array<int, float>
     */
    public const INSTALLMENT_FACTORS = [
        2 => 1.20,
        3 => 1.25,
        4 => 1.30,
        5 => 1.35,
        6 => 1.40,
        7 => 1.45,
        8 => 1.50,
        9 => 1.55,
        10 => 1.60,
    ];

    /**
     * Faktor pengali tarif tahunan: 1,00 untuk sekaligus atau sewa 1 tahun, sesuai tabel untuk bertahap.
     */
    public static function paymentAdjustmentFactor(?string $scheme, int $years): float
    {
        if ($scheme !== 'bertahap' || $years < 2) {
            return 1.0;
        }

        return self::INSTALLMENT_FACTORS[min($years, max(array_keys(self::INSTALLMENT_FACTORS)))];
    }

    public function paymentFactor(): float
    {
        return self::paymentAdjustmentFactor($this->skema_pembayaran, max(1, (int) $this->durasi_sewa_tahun));
    }

    /**
     * Nilai satu termin tahunan (tarif per tahun × faktor); null bila skema sekaligus atau tarif belum diisi.
     */
    public function installmentAmount(?float $annualRate = null): ?float
    {
        $annualRate ??= $this->nilai_sewa_tahunan !== null ? (float) $this->nilai_sewa_tahunan : null;

        if ($this->skema_pembayaran !== 'bertahap' || $annualRate === null || $annualRate <= 0) {
            return null;
        }

        return round($annualRate * $this->paymentFactor(), 2);
    }

    /**
     * Total yang dibayar selama kontrak: tarif per tahun × lama sewa × faktor skema pembayaran.
     */
    public function contractTotalValue(float $annualRate): float
    {
        return round($annualRate * max(1, (int) $this->durasi_sewa_tahun) * $this->paymentFactor(), 2);
    }

    /**
     * Estimasi tarif tahunan yang dilihat pemohon saat mengajukan: tarif aset (tunggal) atau jumlah tarif unit terpilih.
     */
    public function estimatedAnnualTariff(): ?float
    {
        if (! $this->asset) {
            return null;
        }

        $tariff = $this->asset->isMultiUnit()
            ? (float) $this->selected_units->sum('tarif_tahunan')
            : (float) $this->asset->estimasi_tarif_tahunan;

        return $tariff > 0 ? $tariff : null;
    }

    public function isSigningDeadlineLapsed(): bool
    {
        $deadline = $this->signingDeadline();

        return $deadline !== null && $this->status !== 'contract_signed' && now()->gt($deadline);
    }

    /**
     * Nominal pembayaran pertama yang harus disetor penyewa: Termin 1 (tarif × faktor) pada skema bertahap,
     * atau total kontrak pada skema sekaligus. Null selama petugas belum menetapkan nilai sewa.
     */
    public function expectedFirstPayment(): ?float
    {
        if ($this->nilai_sewa_tahunan === null || (float) $this->nilai_sewa_tahunan <= 0) {
            return null;
        }

        if ($this->skema_pembayaran === 'bertahap') {
            return $this->installmentAmount();
        }

        return $this->total_nilai_sewa !== null && (float) $this->total_nilai_sewa > 0
            ? (float) $this->total_nilai_sewa
            : $this->contractTotalValue((float) $this->nilai_sewa_tahunan);
    }

    /**
     * Samakan nominal Termin 1 yang belum lunas dengan nilai sewa terbaru (sekaligus: pelunasan penuh,
     * bertahap: satu termin tahunan). Termin berikutnya tidak disentuh karena nominalnya ditetapkan petugas
     * saat surat pemberitahuan pembayaran diterbitkan.
     */
    public function syncFirstTerminAmount(): void
    {
        $this->payments()
            ->where('termin_ke', 1)
            ->where('status_pembayaran', '!=', 'lunas')
            ->update(['nominal_kewajiban' => $this->expectedFirstPayment()]);
    }

    /**
     * Pembayaran pertama sudah dinyatakan lunas: setoran Termin 1 disahkan petugas. Pada skema sekaligus
     * Termin 1 adalah pelunasan penuh; pada skema bertahap itu setoran tahun pertama.
     */
    public function isFirstPaymentSettled(): bool
    {
        return $this->payments()->where('termin_ke', 1)->where('status_pembayaran', 'lunas')->exists();
    }

    /**
     * Status tujuan yang melewati/mengawali survei dan karenanya tidak boleh dicapai dari tinjauan berkas
     * selama jendela 5 hari kerja pengajuan pada objek ini masih berjalan (keterbukaan bagi peminat lain).
     *
     * @var array<int, string>
     */
    public const WINDOW_GATED_TARGETS = ['field_survey', 'negotiation', 'governor_approval', 'approved'];

    /**
     * Pengajuan di Survei tidak boleh melompati Negosiasi ke tahap persetujuan atau PKS (berlaku di semua jalur).
     */
    public function skippedNegotiationReason(string $newStatus): ?string
    {
        $current = $this->getOriginal('status') ?? $this->status;

        if ($current === 'field_survey' && in_array($newStatus, ['governor_approval', 'approved', 'contract_signed'], true)) {
            return 'Pengajuan tidak dapat melompati tahap Negosiasi: dari Survei lapangan, lanjutkan dahulu ke Negosiasi.';
        }

        return null;
    }

    /**
     * Apakah jendela 5 hari kerja masih berjalan bagi pengajuan di tahap verifikasi berkas (tanpa efek samping).
     */
    public function isSubmissionWindowOpen(): bool
    {
        $current = $this->getOriginal('status') ?? $this->status;

        return $current === 'document_review'
            && ! $this->is_beauty_contest_winner
            && $this->beauty_contest_status !== 'completed'
            && $this->deadline_at !== null
            && now()->lte($this->deadline_at);
    }

    /**
     * Gerbang jendela 5 hari kerja: dari 'document_review' pengajuan tidak boleh maju ke survei (atau lompatan
     * yang melewatinya) sebelum jendela objek berakhir, termasuk peminat tunggal. Bila jendela sudah lewat tetapi
     * pengecekan otomatis belum jalan, evaluasi dijalankan dahulu; hasilnya (seleksi/kedaluwarsa) menolak perpindahan.
     * Mengembalikan pesan penolakan, atau null bila boleh.
     */
    public function submissionWindowBlockReason(string $newStatus): ?string
    {
        $current = $this->getOriginal('status') ?? $this->status;

        if ($current !== 'document_review' || ! in_array($newStatus, self::WINDOW_GATED_TARGETS, true)) {
            return null;
        }

        // Pemenang beauty contest sudah melewati jendela dan seleksi.
        if ($this->is_beauty_contest_winner || $this->beauty_contest_status === 'completed') {
            return null;
        }

        $deadline = $this->deadline_at;

        if (! $deadline) {
            return null;
        }

        $formatted = $deadline->copy()->locale('id')->translatedFormat('l, d F Y \p\u\k\u\l H:i').' WIB';

        if (now()->lte($deadline)) {
            return "Pengajuan belum dapat dimajukan ke survei: jendela 5 hari kerja pengajuan pada objek ini baru berakhir pada {$formatted}. Hal ini menjaga keterbukaan bagi peminat lain.";
        }

        // Jendela sudah lewat: pastikan evaluasi otomatis sudah berjalan sebelum mengizinkan.
        $this->runDeadlineEvaluation();
        $freshStatus = static::query()->whereKey($this->getKey())->value('status');

        return match ($freshStatus) {
            'beauty_contest' => 'Pengajuan tidak dapat dimajukan langsung ke survei: jendela pengajuan telah berakhir dan terdapat lebih dari satu peminat dengan berkas lengkap, sehingga pengajuan ini masuk seleksi beauty contest.',
            'expired' => 'Pengajuan tidak dapat dimajukan ke survei: jendela pengajuan telah berakhir dan berkas persyaratan belum lengkap, sehingga pengajuan ini gugur (kedaluwarsa).',
            'document_review' => null,
            default => 'Status pengajuan telah berubah akibat evaluasi batas waktu; muat ulang halaman dan periksa statusnya.',
        };
    }

    /**
     * Jalankan evaluasi batas waktu untuk objek (atau unit) permohonan ini.
     */
    private function runDeadlineEvaluation(): void
    {
        if ($this->asset?->isMultiUnit()) {
            foreach ($this->selected_units as $unit) {
                static::evaluateDeadlineForUnit($unit);
            }
        }

        static::evaluateDeadlineForAsset($this->asset);
    }

    /**
     * Alasan perpindahan ke status tujuan diblokir oleh syarat dokumen/pembayaran, atau null bila boleh.
     * Satu tempat untuk seluruh jalur ubah status petugas (form edit dan aksi Ubah Status).
     */
    public function transitionBlockReason(string $newStatus): ?string
    {
        $current = $this->getOriginal('status') ?? $this->status;

        if ($windowReason = $this->submissionWindowBlockReason($newStatus)) {
            return $windowReason;
        }

        if ($newStatus === 'approved' && $current !== 'approved') {
            $kepgub = $this->kepgubDocument();

            if (! $kepgub || $kepgub->status_verifikasi !== 'verified' || blank($kepgub->nomor_dokumen) || ! $kepgub->tanggal_dokumen) {
                return 'Status "Disetujui Gubernur" hanya dapat dipilih setelah dokumen Keputusan Gubernur diunggah, terverifikasi, dan nomor serta tanggal penandatanganannya terisi.';
            }
        }

        if ($newStatus === 'contract_signed' && $current !== 'contract_signed') {
            $pks = $this->pksDocument();

            if (! $pks) {
                return 'Status "PKS Ditandatangani & Sewa Aktif" hanya dapat dipilih apabila dokumen Perjanjian Sewa (PKS) telah diunggah dan berstatus Terverifikasi.';
            }

            if (blank($pks->nomor_dokumen) || ! $pks->tanggal_dokumen || ! $pks->tanggal_perjanjian) {
                return 'Nomor, tanggal penandatanganan, dan tanggal perjanjian PKS wajib diisi pada dokumen Perjanjian Sewa agar masa sewa dapat dihitung dan dipantau.';
            }

            if (! $this->isFirstPaymentSettled()) {
                return 'Uang sewa belum dinyatakan lunas. Pembayaran harus dilunasi dan bukti setor diverifikasi sebelum PKS ditandatangani.';
            }

            if ((float) $this->nilai_sewa_tahunan <= 0) {
                return 'Nilai sewa sesuai PKS belum diisi. Isi "Nilai Sewa Sesuai PKS" pada halaman Edit permohonan (panel kanan) sebelum PKS ditandatangani.';
            }

            if ($this->exceedsAssetArea()) {
                return 'Luas sewa melebihi sisa luas objek: permohonan ini meminta '.$this->formatArea($this->requestedArea()).' m², sedangkan sisa luas yang belum disewa hanya '.$this->formatArea((float) $this->asset?->remainingArea($this->id)).' m². Sesuaikan luas yang disepakati atau tolak permohonan.';
            }

            if ($this->isSigningDeadlineLapsed()) {
                return 'Batas 3 bulan penandatanganan PKS sejak Keputusan Gubernur telah terlampaui. Perjanjian sewa batal demi hukum (Pasal 129 ayat 6); periksa tanggal Keputusan Gubernur atau ajukan persetujuan baru.';
            }
        }

        return null;
    }

    /**
     * Luas (m²) yang akan disewa: luas sebagian bila diisi, selain itu seluruh objek.
     */
    public function requestedArea(): float
    {
        return $this->luas_diminta !== null ? (float) $this->luas_diminta : (float) $this->asset?->maxPartialArea();
    }

    /**
     * Penjaga luas total: dengan PKS ini, luas yang disewa pada objek tidak boleh melebihi luas objek yang tercatat.
     */
    public function exceedsAssetArea(): bool
    {
        $asset = $this->asset;

        if (! $asset || ! $asset->acceptsPartialLease() || $asset->maxPartialArea() <= 0) {
            return false;
        }

        return $this->requestedArea() > $asset->remainingArea($this->id) + 0.001;
    }

    /**
     * Pengingat bagi petugas: permohonan sebagian lain yang masih berjalan pada objek yang sama, beserta
     * lokasi yang diminta. Sistem hanya menjaga total luas; tumpang tindih lokasi diperiksa petugas saat survei.
     */
    public function partialLocationOverlapNotice(): ?string
    {
        if (! $this->asset || ! $this->asset->acceptsPartialLease()) {
            return null;
        }

        $others = static::where('asset_id', $this->asset_id)
            ->where('id', '!=', $this->id)
            ->whereNotNull('luas_diminta')
            ->whereNotIn('status', ['rejected', 'expired', 'cancelled'])
            ->get()
            ->filter(fn (Booking $b): bool => $b->status !== 'contract_signed' || $b->contract?->status_perpanjangan !== 'selesai');

        if ($others->isEmpty()) {
            return null;
        }

        return 'Pastikan lokasi tidak bertumpang tindih dengan permohonan sebagian lain pada objek ini: '
            .$others->map(fn (Booking $b): string => "{$b->kode_booking} ({$this->formatArea((float) $b->luas_diminta)} m², ".($b->keterangan_lokasi_sebagian ?: 'lokasi belum dijelaskan').')')->implode('; ').'.';
    }

    private function formatArea(float $area): string
    {
        return rtrim(rtrim(number_format($area, 2, ',', '.'), '0'), ',');
    }

    /**
     * URL Berita Acara Seleksi Beauty Contest.
     */
    public function getBeritaAcaraSeleksiUrlAttribute(): ?string
    {
        if (! $this->beauty_contest_berita_acara_path) {
            return null;
        }

        return route('booking.beauty-contest.berita-acara', $this);
    }

    /**
     * Cek apakah ada dokumen persyaratan yang berstatus 'revision' (diminta perbaikan oleh admin).
     */
    public function hasRevisionDocuments(): bool
    {
        return $this->documents()->where('status_verifikasi', 'revision')->exists();
    }

    /**
     * Permohonan sewa sebagian lain pada objek yang sama yang dapat disatukan ke seleksi beauty contest:
     * masih sebelum persetujuan Gubernur, atau sudah berada di seleksi yang sedang berjalan.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Booking>
     */
    public function beautyContestCandidates()
    {
        if (! $this->asset?->acceptsPartialLease() || $this->luas_diminta === null) {
            return static::query()->whereRaw('1 = 0')->get();
        }

        return static::where('asset_id', $this->asset_id)
            ->where('id', '!=', $this->id)
            ->whereNotNull('luas_diminta')
            ->whereIn('status', ['document_review', 'field_survey', 'negotiation', 'beauty_contest'])
            ->orderBy('kode_booking')
            ->get();
    }

    /**
     * Apakah petugas dapat menyatukan permohonan ini dengan permohonan sebagian lain ke beauty contest
     * (misalnya karena lokasi yang diminta bertumpang tindih walau luasnya muat bersama).
     */
    public function canSendToBeautyContest(): bool
    {
        return in_array($this->status, ['document_review', 'field_survey', 'negotiation', 'beauty_contest'], true)
            && $this->beautyContestCandidates()->isNotEmpty();
    }

    /**
     * Satukan permohonan ini dan permohonan sebagian lain yang bertumpang tindih ke beauty contest.
     * Penjadwalan dan penetapan pemenang memakai alur yang sama dengan seleksi otomatis.
     *
     * @param  array<int, int|string>  $otherBookingIds
     *
     * @throws \DomainException bila ada permohonan yang tidak memenuhi syarat
     */
    public function sendToBeautyContest(array $otherBookingIds, string $reason): void
    {
        $others = $this->beautyContestCandidates()->whereIn('id', array_map('intval', $otherBookingIds))->values();

        if ($others->isEmpty() || $others->count() !== count(array_unique(array_map('intval', $otherBookingIds)))) {
            throw new \DomainException('Pilih permohonan sebagian lain pada objek ini yang masih dapat diseleksi.');
        }

        if (! in_array($this->status, ['document_review', 'field_survey', 'negotiation', 'beauty_contest'], true)) {
            throw new \DomainException('Permohonan ini sudah melewati tahap yang dapat dikirim ke beauty contest.');
        }

        DB::transaction(function () use ($others, $reason): void {
            foreach ($others->prepend($this) as $booking) {
                if ($booking->status === 'beauty_contest') {
                    continue;
                }

                $booking->statusChangeReason = 'Dikirim ke beauty contest oleh petugas (lokasi sewa sebagian bertumpang tindih). Alasan: '.$reason;
                $booking->update([
                    'status' => 'beauty_contest',
                    'is_beauty_contest_winner' => false,
                    'beauty_contest_status' => 'none',
                ]);
            }
        });
    }

    /**
     * Bila setelah ada peserta gugur hanya tersisa satu permohonan pada seleksi objek ini, seleksi tidak lagi
     * diperlukan: permohonan itu dilanjutkan ke verifikasi berkas tanpa beauty contest.
     */
    public function advanceSoleBeautyContestParticipant(): void
    {
        $remaining = static::where('asset_id', $this->asset_id)->where('status', 'beauty_contest')->get();

        if ($remaining->count() !== 1 || $remaining->first()->is_beauty_contest_winner) {
            return;
        }

        $sole = $remaining->first();
        $sole->statusChangeReason = 'Tidak ada lagi pesaing pada objek ini, sehingga pengajuan dilanjutkan tanpa seleksi beauty contest.';
        $sole->update([
            'status' => 'document_review',
            'beauty_contest_status' => 'none',
            'beauty_contest_scheduled_at' => null,
            'beauty_contest_location' => null,
            'beauty_contest_notes' => null,
        ]);
    }

    /**
     * Dapatkan permohonan lain yang bersaing pada objek/unit yang sama.
     */
    public function getCompetingBeautyContestBookings()
    {
        return static::where('id', '!=', $this->id)
            ->where('asset_id', $this->asset_id)
            ->where('status', 'beauty_contest')
            ->get();
    }

    /**
     * Jadwalkan Beauty Contest untuk permohonan ini dan seluruh pemohon pesaingnya pada aset yang sama.
     */
    public function scheduleBeautyContest(\DateTimeInterface $scheduledAt, string $location, ?string $notes = null): int
    {
        $payload = [
            'beauty_contest_scheduled_at' => $scheduledAt,
            'beauty_contest_location' => $location,
            'beauty_contest_notes' => $notes,
            'beauty_contest_status' => 'scheduled',
        ];

        $this->update($payload);

        $competing = $this->getCompetingBeautyContestBookings();
        foreach ($competing as $c) {
            $c->update($payload);
        }

        return 1 + $competing->count();
    }

    /**
     * Tetapkan pemenang Beauty Contest dan selesaikan seleksi:
     * - Pemenang beralih ke 'document_review'.
     * - Peserta lain dialihkan ke 'rejected' dengan alasan objektif.
     */
    public function awardBeautyContestWinner(?string $beritaAcaraPath = null, ?string $catatanAdmin = null): void
    {
        DB::transaction(function () use ($beritaAcaraPath, $catatanAdmin) {
            $this->awardBeautyContestWinnerWithinTransaction($beritaAcaraPath, $catatanAdmin);
        });
    }

    private function awardBeautyContestWinnerWithinTransaction(?string $beritaAcaraPath, ?string $catatanAdmin): void
    {
        $this->update([
            'status' => 'document_review',
            'is_beauty_contest_winner' => true,
            'beauty_contest_status' => 'completed',
            'beauty_contest_berita_acara_path' => $beritaAcaraPath ?? $this->beauty_contest_berita_acara_path,
            'catatan_admin' => $catatanAdmin ? "Ditetapkan sebagai pemenang Beauty Contest. {$catatanAdmin}" : 'Ditetapkan sebagai pemenang seleksi Beauty Contest.',
        ]);

        $competing = $this->getCompetingBeautyContestBookings();
        foreach ($competing as $c) {
            $c->update([
                'status' => 'rejected',
                'is_beauty_contest_winner' => false,
                'beauty_contest_status' => 'completed',
                'beauty_contest_berita_acara_path' => $beritaAcaraPath ?? $c->beauty_contest_berita_acara_path,
                'alasan_penolakan' => 'Tidak terpilih dalam seleksi Beauty Contest (skor evaluasi berada di bawah mitra terpilih).',
                'catatan_admin' => 'Terima kasih atas partisipasinya dalam Beauty Contest. Objek ditetapkan kepada mitra dengan nilai tertinggi sesuai Berita Acara Seleksi.',
            ]);
        }
    }

    /**
     * Sinkronkan status unit aset yang dipilih.
     */
    public function syncUnitStatuses(): void
    {
        foreach ($this->selected_units as $unit) {
            $unit->syncBookingStatus();
        }
    }

    /**
     * Evaluasi batas waktu untuk aset reguler:
     * - Batalkan booking yang belum lengkap jika deadline terlewati.
     * - Kembalikan aset ke 'tersedia' jika tidak ada peminat lengkap yang bertahan.
     * - Arahkan ke 'beauty_contest' jika terdapat >= 2 peminat lengkap.
     */
    public static function evaluateDeadlineForAsset(?Asset $asset): void
    {
        if (! $asset) {
            return;
        }

        $deadline = $asset->booking_deadline_at;
        if (! $deadline || now()->lte($deadline)) {
            return;
        }

        DB::transaction(function () use ($asset) {
            // Kunci baris aset lalu cek ulang: proses lain mungkin sudah mengevaluasi (cegah email/status ganda).
            $locked = Asset::whereKey($asset->id)->lockForUpdate()->first();

            if (! $locked || ! $locked->booking_deadline_at || now()->lte($locked->booking_deadline_at)) {
                return;
            }

            static::evaluateLockedAsset($locked);
            $asset->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private static function evaluateLockedAsset(Asset $asset): void
    {
        $activeBookings = $asset->bookings()
            ->whereNotIn('status', ['rejected', 'expired', 'cancelled', 'contract_signed'])
            ->get();

        if ($activeBookings->isEmpty()) {
            $asset->syncBookingStatus();

            return;
        }

        $completeBookings = collect();

        foreach ($activeBookings as $b) {
            $stats = $b->getCompletenessStats();
            if ($stats['is_complete']) {
                $completeBookings->push($b);
            } else {
                $b->update([
                    'status' => 'expired',
                    'alasan_penolakan' => 'Batas waktu 5 hari kerja terlampaui tanpa kelengkapan berkas persyaratan.',
                    'catatan_admin' => 'Gugur otomatis: Berkas persyaratan tidak dilengkapi hingga batas waktu 5 hari kerja berakhir.',
                ]);
            }
        }

        if ($completeBookings->isEmpty()) {
            if ($asset->acceptsPartialLease()) {
                // Objek yang sebagiannya sudah disewa tidak boleh menjadi tersedia penuh begitu saja.
                $asset->refresh()->syncBookingStatus();
            } else {
                $asset->update([
                    'status_ketersediaan' => 'tersedia',
                    'booking_opened_at' => null,
                    'booking_deadline_at' => null,
                ]);
            }
        } elseif ($completeBookings->count() === 1 || static::partialRequestsFitTogether($asset, $completeBookings)) {
            foreach ($completeBookings as $applicant) {
                if ($applicant->status === 'pending') {
                    $applicant->update(['status' => 'document_review']);
                }
            }
        } else {
            foreach ($completeBookings as $contestant) {
                if (in_array($contestant->status, ['pending', 'document_review'], true)) {
                    $contestant->update(['status' => 'beauty_contest']);
                }
            }
        }
    }

    /**
     * Sewa sebagian: peminat hanya bersaing bila permintaan mereka tidak muat bersama dalam sisa luas objek.
     * Bila muat, masing-masing diproses sendiri dan mendapat PKS sendiri. Kecocokan lokasi bagian yang diminta
     * tetap diperiksa petugas pada tahap survei karena lokasi hanya berupa keterangan teks.
     *
     * @param  Collection<int, Booking>  $bookings
     */
    private static function partialRequestsFitTogether(Asset $asset, $bookings): bool
    {
        if (! $asset->acceptsPartialLease()) {
            return false;
        }

        $remaining = $asset->remainingArea();
        $requested = $bookings->sum(fn (Booking $booking): float => $booking->luas_diminta !== null ? (float) $booking->luas_diminta : $remaining + 1);

        return $requested <= $remaining;
    }

    /**
     * Evaluasi batas waktu untuk unit aset (ruko/kios):
     */
    public static function evaluateDeadlineForUnit(?AssetUnit $unit): void
    {
        if (! $unit) {
            return;
        }

        $deadline = $unit->booking_deadline_at;
        if (! $deadline || now()->lte($deadline)) {
            return;
        }

        DB::transaction(function () use ($unit) {
            // Urutan kunci: aset induk dahulu, lalu unit.
            Asset::whereKey($unit->asset_id)->lockForUpdate()->first();
            $locked = AssetUnit::whereKey($unit->id)->lockForUpdate()->first();

            if (! $locked || ! $locked->booking_deadline_at || now()->lte($locked->booking_deadline_at)) {
                return;
            }

            static::evaluateLockedUnit($locked);
            $unit->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private static function evaluateLockedUnit(AssetUnit $unit): void
    {
        $unitBookings = static::where(function ($q) use ($unit) {
            $q->where('asset_unit_id', $unit->id)
                ->orWhereJsonContains('selected_unit_ids', $unit->id)
                ->orWhereJsonContains('selected_unit_ids', (string) $unit->id);
        })
            ->whereNotIn('status', ['rejected', 'expired', 'cancelled', 'contract_signed'])
            ->get();

        if ($unitBookings->isEmpty()) {
            $unit->syncBookingStatus();

            return;
        }

        $completeBookings = collect();

        foreach ($unitBookings as $b) {
            $stats = $b->getCompletenessStats();
            if ($stats['is_complete']) {
                $completeBookings->push($b);
            } else {
                $b->update([
                    'status' => 'expired',
                    'alasan_penolakan' => 'Batas waktu 5 hari kerja terlampaui tanpa kelengkapan berkas persyaratan.',
                    'catatan_admin' => 'Gugur otomatis: Berkas persyaratan tidak dilengkapi hingga batas waktu 5 hari kerja berakhir.',
                ]);
            }
        }

        if ($completeBookings->isEmpty()) {
            $unit->update([
                'status_ketersediaan' => 'tersedia',
                'booking_opened_at' => null,
                'booking_deadline_at' => null,
            ]);
        } elseif ($completeBookings->count() === 1) {
            $winner = $completeBookings->first();
            if ($winner->status === 'pending') {
                $winner->update(['status' => 'document_review']);
            }
        } else {
            foreach ($completeBookings as $contestant) {
                if (in_array($contestant->status, ['pending', 'document_review'], true)) {
                    $contestant->update(['status' => 'beauty_contest']);
                }
            }
        }
    }

    /**
     * Evaluasi seluruh aset dan unit yang memiliki batas waktu kedaluwarsa.
     */
    public static function evaluateAllDeadlines(): array
    {
        $expiredAssetsCount = 0;

        $assets = Asset::whereNotNull('booking_deadline_at')
            ->where('booking_deadline_at', '<', now())
            ->get();

        foreach ($assets as $asset) {
            $beforeStatus = $asset->status_ketersediaan;
            static::evaluateDeadlineForAsset($asset);
            $asset->refresh();
            if ($beforeStatus === 'proses_booking' && $asset->status_ketersediaan === 'tersedia') {
                $expiredAssetsCount++;
            }
        }

        $units = AssetUnit::whereNotNull('booking_deadline_at')
            ->where('booking_deadline_at', '<', now())
            ->get();

        foreach ($units as $unit) {
            $beforeStatus = $unit->status_ketersediaan;
            static::evaluateDeadlineForUnit($unit);
            $unit->refresh();
            if ($beforeStatus === 'proses_booking' && $unit->status_ketersediaan === 'tersedia') {
                $expiredAssetsCount++;
            }
        }

        return [
            'assets_reverted' => $expiredAssetsCount,
            'bookings_expired' => static::where('status', 'expired')->count(),
            'beauty_contest_active' => static::where('status', 'beauty_contest')->count(),
        ];
    }
}
