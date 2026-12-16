<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\ApplicantRestriction;
use App\Models\Booking;
use App\Services\BookingCancellationService;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    /**
     * Dibuka dari daftar dengan tab relasi tertentu (mis. Pelunasan Uang Sewa): gulir ke bagian tab itu.
     */
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_END,
            fn (): HtmlString => new HtmlString(<<<'HTML'
                <script>
                    (function () {
                        const scrollToRelations = () => {
                            if (! new URLSearchParams(window.location.search).has('activeRelationManager')) { return; }
                            const target = document.querySelector('.fi-resource-relation-managers');
                            if (target) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
                        };
                        setTimeout(scrollToRelations, 300);
                    })();
                </script>
                HTML),
            scopes: static::class,
        );
    }

    protected function beforeSave(): void
    {
        /** @var Booking $record */
        $record = $this->getRecord();
        $newStatus = $this->data['status'] ?? null;

        // Syarat status dinilai atas isian form yang sedang disimpan, bukan data lama di database.
        $record->fill(Arr::only($this->data, ['nilai_sewa_tahunan', 'total_nilai_sewa']));

        if ($newStatus && ! $record->canAdminTransitionTo($newStatus)) {
            Notification::make()
                ->title('Perpindahan Status Tidak Diizinkan')
                ->body("Status \"{$record->status_label}\" tidak dapat langsung diubah ke status yang dipilih.")
                ->danger()
                ->send();

            $this->halt();
        }

        if ($newStatus && ($blockReason = $record->transitionBlockReason($newStatus))) {
            Notification::make()
                ->title('Syarat Perpindahan Status Belum Terpenuhi')
                ->body($blockReason)
                ->danger()
                ->send();

            $this->halt();
        }
    }

    protected function afterSave(): void
    {
        /** @var Booking $record */
        $record = $this->getRecord();
        $record->asset?->syncBookingStatus();
    }

    public function getSubheading(): ?string
    {
        /** @var Booking $record */
        $record = $this->getRecord();
        $deadline = $record->signingDeadline();

        if ($record->awaitsApprovalStatusChange()) {
            return 'LANGKAH BERIKUTNYA: '.Booking::APPROVAL_STATUS_HINT;
        }

        if (! $deadline || in_array($record->status, ['rejected', 'expired', 'cancelled'], true)) {
            return null;
        }

        $signedOn = $record->kepgubDate()->format('d/m/Y');
        $until = $deadline->format('d/m/Y');

        if ($record->status === 'contract_signed') {
            return "Keputusan Gubernur ditandatangani {$signedOn}.";
        }

        if ($record->isSigningDeadlineLapsed()) {
            return "BATAS 3 BULAN TERLAMPAUI: Keputusan Gubernur ditandatangani {$signedOn}, batas penandatanganan PKS {$until}. Sewa batal demi hukum (Pasal 129 ayat 6); periksa tanggal Kepgub atau ajukan persetujuan baru.";
        }

        $remaining = (int) now()->startOfDay()->diffInDays($deadline->copy()->startOfDay());

        return "Keputusan Gubernur ditandatangani {$signedOn}. Batas penandatanganan PKS: {$until} (sisa {$remaining} hari).";
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('jadwalkan_bc')
                ->label('Jadwalkan Seleksi')
                ->icon('heroicon-o-calendar-days')
                ->color('purple')
                ->visible(fn (Booking $record): bool => $record->status === 'beauty_contest')
                ->form([
                    Forms\Components\DateTimePicker::make('beauty_contest_scheduled_at')
                        ->label('Waktu Pelaksanaan Beauty Contest')
                        ->required()
                        ->default(fn (Booking $record) => $record->beauty_contest_scheduled_at ?? now()->addWeekdays(2)->setTime(9, 30)),
                    Forms\Components\TextInput::make('beauty_contest_location')
                        ->label('Tempat / Tautan Virtual Meet')
                        ->required()
                        ->default(fn (Booking $record) => $record->beauty_contest_location ?? 'Ruang Rapat Kantor UPTD Pengamanan & Pemanfaatan Aset, Jl. Ciliwung No. 11 Bandung'),
                    Forms\Components\Textarea::make('beauty_contest_notes')
                        ->label('Petunjuk Materi Paparan Bagi Peminat')
                        ->default(fn (Booking $record) => $record->beauty_contest_notes ?? 'Peserta menyiapkan materi paparan rencana usaha, kesiapan modal, dan estimasi dampak PAD (durasi 30 menit).')
                        ->rows(3),
                ])
                ->action(function (Booking $record, array $data): void {
                    $count = $record->scheduleBeautyContest(
                        Carbon::parse($data['beauty_contest_scheduled_at']),
                        $data['beauty_contest_location'],
                        $data['beauty_contest_notes']
                    );
                    $this->refreshFormData(['beauty_contest_scheduled_at', 'beauty_contest_location', 'beauty_contest_notes']);

                    Notification::make()
                        ->title('Jadwal Beauty Contest Ditetapkan')
                        ->body("Jadwal disinkronkan ke {$count} pemohon yang bersaing pada objek ini.")
                        ->success()
                        ->send();
                }),

            Actions\Action::make('tetapkan_pemenang_bc')
                ->label('Tetapkan Pemenang')
                ->icon('heroicon-o-trophy')
                ->color('warning')
                ->visible(fn (Booking $record): bool => $record->status === 'beauty_contest')
                ->requiresConfirmation()
                ->modalHeading('Tetapkan Pemenang Seleksi Beauty Contest')
                ->form([
                    Forms\Components\FileUpload::make('beauty_contest_berita_acara_path')
                        ->label('Unggah Berita Acara Seleksi (.pdf)')
                        ->required()
                        ->helperText('Wajib dilampirkan; dapat dilihat oleh seluruh peserta seleksi sebagai dasar penetapan.')
                        ->disk('local')
                        ->directory('booking-documents')
                        ->acceptedFileTypes(['application/pdf']),
                    Forms\Components\Textarea::make('catatan_admin')
                        ->label('Catatan Penetapan Hasil Evaluasi UPTD')
                        ->rows(2),
                ])
                ->action(function (Booking $record, array $data): void {
                    $record->awardBeautyContestWinner(
                        $data['beauty_contest_berita_acara_path'] ?? null,
                        $data['catatan_admin'] ?? null
                    );
                    $this->refreshFormData(['status', 'is_beauty_contest_winner', 'catatan_admin', 'beauty_contest_berita_acara_path']);

                    Notification::make()
                        ->title('Pemenang Beauty Contest Ditetapkan')
                        ->body("{$record->nama_pemohon} ditetapkan sebagai pemenang sewa objek ini.")
                        ->success()
                        ->send();
                }),

            Actions\Action::make('kirim_ke_bc')
                ->label('Kirim ke Beauty Contest')
                ->icon('heroicon-o-scale')
                ->color('purple')
                ->visible(fn (Booking $record): bool => $record->canSendToBeautyContest())
                ->modalHeading('Kirim ke Beauty Contest')
                ->modalDescription('Untuk sewa sebagian yang lokasinya bertumpang tindih walau luasnya muat bersama. Permohonan ini dan yang Anda pilih masuk seleksi; seleksi dijadwalkan dan pemenang ditetapkan seperti biasa, sedangkan peserta lain ditolak. Dicatat pada riwayat status dan pemohon diberi tahu.')
                ->form(fn (Booking $record): array => [
                    Forms\Components\CheckboxList::make('permohonan_lain')
                        ->label('Permohonan lain yang lokasinya bertumpang tindih')
                        ->options($record->beautyContestCandidates()->mapWithKeys(fn (Booking $b): array => [
                            $b->id => "{$b->kode_booking} · {$b->nama_pemohon} · ".rtrim(rtrim(number_format((float) $b->luas_diminta, 2, ',', '.'), '0'), ',').' m² · '.($b->keterangan_lokasi_sebagian ?: 'lokasi belum dijelaskan'),
                        ])->all())
                        ->required(),
                    Forms\Components\Textarea::make('alasan')
                        ->label('Alasan')
                        ->helperText('Wajib diisi, tersimpan sebagai riwayat dan dapat diaudit.')
                        ->required()
                        ->minLength(10)
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(function (Booking $record, array $data): void {
                    try {
                        $record->sendToBeautyContest($data['permohonan_lain'], $data['alasan']);
                    } catch (\DomainException $e) {
                        Notification::make()
                            ->title('Tidak Dapat Dikirim ke Beauty Contest')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $this->refreshFormData(['status']);

                    Notification::make()
                        ->title('Dikirim ke Beauty Contest')
                        ->body('Jadwalkan seleksi dan tetapkan pemenang seperti biasa.')
                        ->success()
                        ->send();
                }),

            Actions\Action::make('batalkan_pengajuan')
                ->label('Batalkan Pengajuan')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (Booking $record): bool => app(BookingCancellationService::class)->canCancel($record, Auth::user()))
                ->modalHeading('Batalkan Pengajuan')
                ->modalDescription('Peminat akan tercatat dalam Daftar Pembatasan Pemohon untuk aset ini dan tidak dapat mengajukan lagi ke aset ini. Pembatalan dicatat pada riwayat status dan peminat diberi tahu lewat email. Tindakan ini tidak dapat diurungkan dari halaman ini.')
                ->modalSubmitActionLabel('Ya, Batalkan Pengajuan')
                ->form(fn (Booking $record): array => [
                    Forms\Components\Radio::make('kategori_alasan')
                        ->label('Alasan Pembatalan')
                        ->options(function () use ($record): array {
                            $options = ApplicantRestriction::KATEGORI_LABELS;

                            if (! $record->isSigningDeadlineLapsed()) {
                                unset($options[ApplicantRestriction::KATEGORI_BATAL_DEMI_HUKUM]);
                            }

                            return $options;
                        })
                        ->required()
                        ->live(),
                    Forms\Components\Textarea::make('catatan')
                        ->label('Catatan')
                        ->helperText('Wajib diisi untuk alasan lain; tersimpan pada riwayat dan Daftar Pembatasan Pemohon.')
                        ->required(fn (Forms\Get $get): bool => $get('kategori_alasan') === ApplicantRestriction::KATEGORI_ALASAN_LAIN)
                        ->minLength(10)
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(function (Booking $record, array $data): void {
                    try {
                        app(BookingCancellationService::class)->cancel($record, Auth::user(), $data['kategori_alasan'], $data['catatan'] ?? null);
                    } catch (\DomainException $e) {
                        Notification::make()
                            ->title('Pengajuan Tidak Dapat Dibatalkan')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $this->refreshFormData(['status']);

                    Notification::make()
                        ->title('Pengajuan Dibatalkan')
                        ->body('Peminat tercatat dalam Daftar Pembatasan Pemohon dan telah diberi tahu lewat email.')
                        ->success()
                        ->send();
                }),

            Actions\Action::make('pulihkan_permohonan')
                ->label('Pulihkan Permohonan')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn (Booking $record): bool => (bool) Auth::user()?->can('restoreRejected', $record))
                ->requiresConfirmation()
                ->modalHeading('Pulihkan Permohonan yang Ditolak')
                ->modalDescription('Permohonan akan kembali ke tahap Verifikasi Berkas. Kewenangan khusus Kepala UPTD. Tindakan ini dicatat pada riwayat status dan pemohon akan diberi tahu.')
                ->form([
                    Forms\Components\Textarea::make('alasan_pemulihan')
                        ->label('Alasan Pemulihan')
                        ->helperText('Wajib diisi, tersimpan sebagai riwayat dan dapat diaudit.')
                        ->required()
                        ->minLength(10)
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(function (Booking $record, array $data): void {
                    try {
                        $record->restoreFromRejection(Auth::user(), $data['alasan_pemulihan']);
                    } catch (\DomainException $e) {
                        Notification::make()
                            ->title('Permohonan Tidak Dapat Dipulihkan')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $this->refreshFormData(['status', 'alasan_penolakan', 'catatan_admin']);

                    Notification::make()
                        ->title('Permohonan Dipulihkan')
                        ->body('Status kembali ke Verifikasi Berkas dan tercatat pada riwayat.')
                        ->success()
                        ->send();
                }),

            Actions\Action::make('lihat_portal_pemohon')
                ->label('Pratinjau Portal Pemohon')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->url(fn (Booking $record): string => route('booking.status', $record->kode_booking), true),

            Actions\Action::make('riwayat_audit')
                ->label('Riwayat Perubahan')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->modalHeading(fn (Booking $record): string => 'Riwayat Perubahan '.$record->kode_booking)
                ->modalContent(fn (Booking $record) => view('filament.booking-audit-log', [
                    'logs' => $record->auditLogs()->with('user')->get(),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup'),

            Actions\ActionGroup::make([
                Actions\DeleteAction::make()
                    ->label('Hapus Pengajuan Permanen'),
            ])
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->tooltip('Tindakan Lainnya'),
        ];
    }
}
