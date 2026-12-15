<?php

namespace App\Filament\Resources\BookingResource\RelationManagers;

use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Components\Tab;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\CreateAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    protected static ?string $title = 'Kelengkapan Dokumen Administrasi & Sewa';

    protected static ?string $modelLabel = 'Dokumen Persyaratan';

    private function isKepgubRequirement(mixed $requirementId): bool
    {
        return filled($requirementId)
            && BookingRequirement::whereKey($requirementId)->where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->exists();
    }

    private function remindApprovalStatusChange(): void
    {
        $booking = $this->getOwnerRecord()->fresh();

        if ($booking?->awaitsApprovalStatusChange()) {
            Notification::make()
                ->title('Langkah berikutnya: ubah status')
                ->body(Booking::APPROVAL_STATUS_HINT)
                ->warning()
                ->persistent()
                ->send();
        }
    }

    private function isPksRequirement(mixed $requirementId): bool
    {
        return filled($requirementId)
            && BookingRequirement::whereKey($requirementId)->where('kode', 'REQ_PERJANJIAN_SEWA')->exists();
    }

    /**
     * Keputusan Gubernur dan PKS wajib bernomor dan bertanggal: tanggalnya menjadi dasar batas 3 bulan
     * dan masa sewa yang dipantau.
     */
    private function requiresNumberAndDate(mixed $requirementId): bool
    {
        return $this->isKepgubRequirement($requirementId) || $this->isPksRequirement($requirementId);
    }

    /**
     * Pesan penolakan bila PKS dicatat sebelum setoran pertama lunas (juga dijaga di model BookingDocument).
     */
    private function pksBlockedMessage(mixed $requirementId): ?string
    {
        if (blank($requirementId)) {
            return null;
        }

        return BookingDocument::blockedMessageFor(
            $this->getOwnerRecord(),
            BookingRequirement::whereKey($requirementId)->value('kode'),
        );
    }

    /**
     * Hentikan aksi dengan pemberitahuan jelas bila PKS belum boleh dicatat.
     */
    private function haltIfPksBlocked(mixed $requirementId, Action $action): void
    {
        if ($message = $this->pksBlockedMessage($requirementId)) {
            Notification::make()
                ->title('PKS Belum Dapat Dicatat')
                ->body($message)
                ->danger()
                ->send();

            $action->halt();
        }
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('booking_requirement_id')
                    ->label('Jenis Dokumen / Persyaratan')
                    ->options(function () {
                        $adminReqs = BookingRequirement::where('kategori', 'administrasi')
                            ->where('diunggah_oleh', 'admin')
                            ->orderBy('urutan')
                            ->pluck('nama_persyaratan', 'id')
                            ->toArray();

                        $pemohonReqs = BookingRequirement::where('kategori', 'pemohon')
                            ->orderBy('urutan')
                            ->pluck('nama_persyaratan', 'id')
                            ->toArray();

                        return [
                            '1. Berkas Administrasi & Penetapan Sewa (Diinput Admin UPTD)' => $adminReqs,
                            '2. Berkas Pengajuan Pemohon' => $pemohonReqs,
                        ];
                    })
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Forms\Set $set): void {
                        // Tanggal Keputusan Gubernur dan PKS adalah tanggal penandatanganan, bukan tanggal unggah.
                        if ($this->requiresNumberAndDate($state)) {
                            $set('tanggal_dokumen', null);
                        }

                        if (! $this->isPksRequirement($state)) {
                            $set('tanggal_perjanjian', null);
                        }
                    })
                    ->helperText(function (Forms\Get $get) {
                        $reqId = $get('booking_requirement_id');
                        if (! $reqId) {
                            return 'Pilih jenis berkas kelengkapan yang akan diinput.';
                        }

                        $req = BookingRequirement::find($reqId);
                        if (! $req) {
                            return null;
                        }

                        if ($req->kode === 'REQ_KEPUTUSAN_GUBERNUR') {
                            return 'Hasil tahap Persetujuan Gubernur. Isi nomor dan TANGGAL PENANDATANGANAN sesuai Keputusan Gubernur (bukan tanggal diterima UPTD): tanggal ini memulai batas 3 bulan penandatanganan PKS.';
                        }

                        if ($req->kode === 'REQ_PERJANJIAN_SEWA') {
                            if ($blocked = $this->pksBlockedMessage($reqId)) {
                                return $blocked;
                            }

                            return 'Isi nomor, TANGGAL PENANDATANGANAN PKS, dan TANGGAL PERJANJIAN. Tanggal perjanjian menjadi awal masa sewa aktif dan dasar pemantauan jatuh tempo kontrak.';
                        }

                        if ($req->kode === 'REQ_ADDENDUM_PKS') {
                            return 'Opsional: Dapat diinput lebih dari satu kali untuk dokumen Addendum PKS (Addendum I, II, dst.).';
                        }

                        if ($req->diunggah_oleh === 'admin') {
                            return 'Berkas resmi ini diterbitkan dan diinput oleh Tim UPTD BPKAD Jawa Barat.';
                        }

                        return 'Berkas pendukung kelengkapan permohonan dari mitra pemohon.';
                    })
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('nomor_dokumen')
                    ->label('Nomor Dokumen / Surat')
                    ->placeholder('Contoh: 015/PKS/BPKAD/2026, 032/Kepgub/2026, atau No. STS Kasda')
                    ->required(fn (Forms\Get $get): bool => $this->requiresNumberAndDate($get('booking_requirement_id')))
                    ->maxLength(255),

                Forms\Components\DatePicker::make('tanggal_dokumen')
                    ->label(fn (Forms\Get $get): string => match (true) {
                        $this->isKepgubRequirement($get('booking_requirement_id')) => 'Tanggal Penandatanganan Keputusan Gubernur',
                        $this->isPksRequirement($get('booking_requirement_id')) => 'Tanggal Penandatanganan PKS',
                        default => 'Tanggal Dokumen',
                    })
                    ->default(now())
                    ->required(fn (Forms\Get $get): bool => $this->requiresNumberAndDate($get('booking_requirement_id')))
                    ->rules([
                        fn (Forms\Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                            if (blank($value) || ! $this->isKepgubRequirement($get('booking_requirement_id'))) {
                                return;
                            }

                            $date = Carbon::parse($value)->startOfDay();

                            if ($date->isFuture()) {
                                $fail('Tanggal penandatanganan Keputusan Gubernur tidak boleh di masa depan.');
                            }

                            $bookedAt = $this->getOwnerRecord()->tanggal_booking;
                            if ($bookedAt && $date->lt($bookedAt->copy()->startOfDay())) {
                                $fail('Tanggal Keputusan Gubernur tidak boleh sebelum tanggal pengajuan booking ('.$bookedAt->format('d/m/Y').').');
                            }
                        },
                    ]),

                Forms\Components\DatePicker::make('tanggal_perjanjian')
                    ->label('Tanggal Perjanjian')
                    ->helperText('Tanggal berlakunya perjanjian: menjadi patokan awal masa sewa aktif dan jatuh tempo kontrak.')
                    ->visible(fn (Forms\Get $get): bool => $this->isPksRequirement($get('booking_requirement_id')))
                    ->required(fn (Forms\Get $get): bool => $this->isPksRequirement($get('booking_requirement_id')))
                    ->dehydratedWhenHidden(false),

                Forms\Components\FileUpload::make('file_path')
                    ->label('Upload File Dokumen (PDF / Scan)')
                    ->required(fn (Forms\Get $get): bool => $this->isKepgubRequirement($get('booking_requirement_id')))
                    ->disk('local')
                    ->directory('booking-documents')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(25600)
                    ->openable()
                    ->downloadable()
                    ->columnSpanFull(),

                Forms\Components\Select::make('status_verifikasi')
                    ->label('Status Hasil Verifikasi')
                    ->options([
                        'verified' => 'Valid & Terverifikasi',
                        'pending' => 'Sedang Ditelaah',
                        'revision' => 'Perlu Perbaikan / Kurang',
                        'rejected' => 'Tidak Memenuhi Syarat (TMS)',
                        'not_processed' => 'Tidak Diproses (pengajuan ditutup)',
                    ])
                    ->default('verified')
                    ->required(),

                Forms\Components\Textarea::make('catatan')
                    ->label('Catatan Verifikator UPTD')
                    ->placeholder('Catatan kelengkapan berkas fisik / hasil negosiasi / paraf pejabat...')
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('nomor_dokumen')
            ->columns([
                Tables\Columns\TextColumn::make('requirement.nama_persyaratan')
                    ->label('Jenis Dokumen')
                    ->weight('bold')
                    ->wrap()
                    ->description(function ($record) {
                        if (! $record->requirement) {
                            return null;
                        }

                        if ($record->requirement->diunggah_oleh === 'admin') {
                            return 'Diterbitkan & Diinput Admin UPTD';
                        }

                        return 'Dokumen Pengajuan Pemohon';
                    })
                    ->searchable(),

                Tables\Columns\TextColumn::make('nomor_dokumen')
                    ->label('No. Dokumen')
                    ->copyable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('tanggal_dokumen')
                    ->label('Tgl Dokumen')
                    ->date('d M Y')
                    ->description(function ($record): ?string {
                        if ($record->requirement?->kode === 'REQ_PERJANJIAN_SEWA' && $record->tanggal_perjanjian) {
                            return 'Mulai sewa: '.$record->tanggal_perjanjian->translatedFormat('d M Y');
                        }

                        if ($record->requirement?->kode !== 'REQ_KEPUTUSAN_GUBERNUR' || ! $record->tanggal_dokumen) {
                            return null;
                        }

                        $lines = [];
                        $lateDays = (int) $record->tanggal_dokumen->copy()->startOfDay()->diffInDays($record->created_at->copy()->startOfDay());
                        if ($lateDays >= 1) {
                            $lines[] = "Diterima {$lateDays} hari setelah ditandatangani";
                        }

                        $deadline = $record->tanggal_dokumen->copy()->addMonthsNoOverflow(3);
                        $lapsed = $record->booking?->status !== 'contract_signed' && $deadline->endOfDay()->isPast();
                        $lines[] = 'Batas PKS: '.$deadline->translatedFormat('d M Y').($lapsed ? ' (LEWAT)' : '');

                        return implode(' • ', $lines);
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('status_verifikasi')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'verified' => 'success',
                        'pending' => 'warning',
                        'revision' => 'danger',
                        'rejected', 'not_processed' => 'gray',
                        default => 'secondary',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'verified' => 'Terverifikasi',
                        'pending' => 'Menunggu',
                        'revision' => 'Revisi',
                        'rejected' => 'TMS',
                        'not_processed' => 'Tidak Diproses',
                        default => $state,
                    }),

                Tables\Columns\TextColumn::make('file_path')
                    ->label('Berkas')
                    ->formatStateUsing(fn ($state) => $state ? 'Lihat / Unduh' : '-')
                    ->url(fn ($record) => $record->file_path ? route('booking.documents.view', $record) : null, true)
                    ->color('primary')
                    ->icon('heroicon-o-document-arrow-down'),

                Tables\Columns\TextColumn::make('admin.name')
                    ->label('Diinput Oleh')
                    ->formatStateUsing(fn ($state, $record) => $state ?: ($record->booking?->nama_pemohon.' (Mitra)'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status_verifikasi')
                    ->options([
                        'verified' => 'Terverifikasi',
                        'pending' => 'Menunggu',
                        'revision' => 'Revisi',
                        'rejected' => 'TMS',
                        'not_processed' => 'Tidak Diproses',
                    ]),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Input Berkas Dokumen')
                    ->before(fn (array $data, CreateAction $action) => $this->haltIfPksBlocked($data['booking_requirement_id'] ?? null, $action))
                    ->after(fn () => $this->remindApprovalStatusChange())
                    ->mutateFormDataUsing(function (array $data): array {
                        $data['admin_id'] = Auth::id();

                        return $data;
                    }),
            ])
            ->actions([
                Action::make('verifikasi')
                    ->label('Verifikasi')
                    ->tooltip('Verifikasi Dokumen')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->iconButton()
                    ->requiresConfirmation()
                    ->visible(fn ($record): bool => $record->status_verifikasi !== 'verified')
                    ->action(function ($record, Action $action): void {
                        $this->haltIfPksBlocked($record->booking_requirement_id, $action);

                        $record->update([
                            'status_verifikasi' => 'verified',
                            'admin_id' => Auth::id(),
                        ]);

                        $this->remindApprovalStatusChange();
                    }),
                Action::make('minta_revisi')
                    ->label('Minta Revisi')
                    ->tooltip('Minta Revisi Dokumen')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->iconButton()
                    ->visible(fn ($record): bool => $record->status_verifikasi === 'pending')
                    ->form([
                        Forms\Components\Textarea::make('catatan')
                            ->label('Catatan Perbaikan untuk Pemohon')
                            ->required()
                            ->rows(3),
                    ])
                    ->action(fn ($record, array $data) => $record->update([
                        'status_verifikasi' => 'revision',
                        'catatan' => $data['catatan'],
                        'admin_id' => Auth::id(),
                    ])),
                EditAction::make()
                    ->before(fn (array $data, EditAction $action) => $this->haltIfPksBlocked($data['booking_requirement_id'] ?? null, $action))
                    ->after(fn () => $this->remindApprovalStatusChange()),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public function getTabs(): array
    {
        return [
            'pemohon' => Tab::make('Berkas Pengajuan Pemohon')
                ->badge(fn (): ?int => $this->countPendingDocuments('pemohon'))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('requirement', fn ($q) => $q->where('kategori', 'pemohon'))),
            'administrasi' => Tab::make('Berkas Administrasi & Sewa (7 Berkas)')
                ->badge(fn (): ?int => $this->countPendingDocuments('administrasi'))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('requirement', fn ($q) => $q->where('kategori', 'administrasi'))),
            'all' => Tab::make('Semua Dokumen'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'pemohon';
    }

    /**
     * Hitung dokumen berstatus pending untuk kategori persyaratan tertentu.
     */
    protected function countPendingDocuments(string $kategori): ?int
    {
        $count = $this->getOwnerRecord()->documents()
            ->where('status_verifikasi', 'pending')
            ->whereHas('requirement', fn ($q) => $q->where('kategori', $kategori))
            ->count();

        return $count > 0 ? $count : null;
    }
}
