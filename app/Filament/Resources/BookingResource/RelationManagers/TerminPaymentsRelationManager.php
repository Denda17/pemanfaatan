<?php

namespace App\Filament\Resources\BookingResource\RelationManagers;

use App\Models\BookingPayment;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Facades\FilamentView;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class TerminPaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $modelLabel = 'Setoran Termin Kasda';

    /**
     * Tabel setoran lebar (banyak kolom): font dikecilkan dan tabel bisa digeser ke samping.
     * Penanda hanya dimuat oleh komponen ini sehingga tabel lain tidak terpengaruh.
     */
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            TablesRenderHook::HEADER_BEFORE,
            fn (): HtmlString => new HtmlString(<<<'HTML'
                <span class="termin-kasda-marker" hidden></span>
                <style>
                    .fi-ta:has(.termin-kasda-marker), .fi-ta:has(.termin-kasda-marker) .fi-ta-ctn { min-width: 0; max-width: 100%; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-content { overflow-x: auto !important; max-width: 100%; scrollbar-width: auto; scrollbar-color: #9ca3af #f3f4f6; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-content::-webkit-scrollbar { height: 14px; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-content::-webkit-scrollbar-track { background: #f3f4f6; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-content::-webkit-scrollbar-thumb { background: #9ca3af; border-radius: 7px; border: 3px solid #f3f4f6; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-header-cell { padding: .5rem .5rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-table { width: max-content !important; min-width: 100% !important; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-header-cell, .fi-ta:has(.termin-kasda-marker) .fi-ta-header-cell *,
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-cell, .fi-ta:has(.termin-kasda-marker) .fi-ta-cell * { white-space: nowrap !important; overflow-wrap: normal !important; word-break: normal !important; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-header-cell-label { font-size: .6875rem; line-height: 1rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-table th:first-child, .fi-ta:has(.termin-kasda-marker) .fi-ta-table td:first-child { min-width: 14rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-actions { flex-wrap: wrap !important; align-items: flex-start; gap: .375rem .75rem; width: 15rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-actions, .fi-ta:has(.termin-kasda-marker) .fi-ta-actions * { white-space: normal !important; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-actions .fi-link { max-width: 14rem; justify-content: flex-start; text-align: left; line-height: 1.2; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-cell > * { padding-left: .5rem; padding-right: .5rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-text-item-label { font-size: .75rem; line-height: 1.1rem; }
                    .fi-ta:has(.termin-kasda-marker) .fi-ta-text .text-sm { font-size: .6875rem; line-height: 1rem; }
                </style>
                HTML),
            scopes: static::class,
        );
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return $ownerRecord->skema_pembayaran === 'bertahap'
            ? 'Riwayat Setoran Termin Kasda (Skema Bertahap)'
            : 'Pelunasan Uang Sewa (Sekaligus)';
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return true;
    }

    public static function terminLabel(BookingPayment $payment): string
    {
        return $payment->booking?->skema_pembayaran === 'bertahap'
            ? 'Termin ke-'.$payment->termin_ke
            : 'Pelunasan Uang Sewa (Sekaligus)';
    }

    /**
     * Nominal yang seharusnya disetor: kewajiban pada baris termin, atau Termin 1 menurut nilai sewa booking.
     */
    public static function expectedAmount(BookingPayment $payment): ?float
    {
        if ($payment->nominal_kewajiban !== null) {
            return (float) $payment->nominal_kewajiban;
        }

        return (int) $payment->termin_ke === 1 ? $payment->booking?->expectedFirstPayment() : null;
    }

    public static function differs(mixed $deposited, ?float $expected): bool
    {
        return $expected !== null && filled($deposited) && abs((float) $deposited - $expected) > 0.5;
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('termin_ke')
                    ->label('Termin Ke-')
                    ->numeric()
                    ->required(),

                Forms\Components\TextInput::make('tahun_ke')
                    ->label('Tahun / Periode Kontrak')
                    ->placeholder('Contoh: Tahun ke-2')
                    ->maxLength(50),

                Forms\Components\DatePicker::make('tanggal_jatuh_tempo')
                    ->label('Tanggal Jatuh Tempo (Sesuai PKS)'),

                Forms\Components\TextInput::make('nominal_kewajiban')
                    ->label('Nominal Tagihan / Kewajiban (Rp)')
                    ->numeric()
                    ->prefix('Rp')
                    ->default(fn (): ?float => $this->getOwnerRecord()->expectedFirstPayment())
                    ->helperText('Terisi dari nilai sewa: total kontrak (sekaligus) atau tarif tahunan × faktor penyesuaian (bertahap).'),

                Forms\Components\TextInput::make('kode_pembayaran')
                    ->label('Kode Pembayaran / Billing Kasda')
                    ->maxLength(100),

                Forms\Components\TextInput::make('nomor_surat')
                    ->label('Nomor Surat Pemberitahuan Pembayaran')
                    ->maxLength(100),

                Forms\Components\DatePicker::make('tanggal_surat')
                    ->label('Tanggal Surat Pemberitahuan Pembayaran'),

                Forms\Components\FileUpload::make('kode_bayar_file_path')
                    ->label('Surat Pemberitahuan Pembayaran (PDF/Gambar)')
                    ->disk('local')
                    ->directory('booking-termin-billing')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(10240)
                    ->openable()
                    ->downloadable()
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('nominal_disetor')
                    ->label('Nominal Setoran Riil (Rp)')
                    ->numeric()
                    ->prefix('Rp')
                    ->disabled(fn (?BookingPayment $record): bool => $record?->status_pembayaran === 'lunas')
                    ->helperText(fn (?BookingPayment $record): ?string => $record?->status_pembayaran === 'lunas'
                        ? 'Terkunci: setoran sudah lunas. Gunakan tindakan Koreksi / Batalkan Pengesahan.'
                        : null),

                Forms\Components\TextInput::make('nomor_sts')
                    ->label('Nomor STS / NTPD / No. Transaksi BJB')
                    ->maxLength(100),

                Forms\Components\DatePicker::make('tanggal_bayar')
                    ->label('Tanggal Penyetoran ke Kasda'),

                Forms\Components\Select::make('status_pembayaran')
                    ->label('Status Verifikasi Setoran')
                    ->options(fn (?BookingPayment $record): array => array_filter([
                        'menunggu_pembayaran' => 'Belum Dibayar',
                        'kode_diminta' => 'Diminta Kode Bayar oleh Penyewa',
                        'kode_terbit' => 'Kode Bayar Terbit (Siap Dibayar)',
                        'pending_verifikasi' => 'Menunggu Verifikasi Kasda',
                        'lunas' => $record?->status_pembayaran === 'lunas' ? 'Lunas (Disetor ke Rekening Kasda)' : null,
                        'ditolak' => 'Perlu Perbaikan / Ditolak',
                    ], fn (?string $label): bool => $label !== null))
                    ->required()
                    ->rules([
                        fn (?BookingPayment $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                            if ($value === 'lunas' && $record?->status_pembayaran !== 'lunas') {
                                $fail('Status Lunas hanya dapat diberikan lewat tindakan Sahkan Lunas.');
                            }
                        },
                    ])
                    ->disabled(fn (?BookingPayment $record): bool => $record?->status_pembayaran === 'lunas')
                    ->helperText('Status Lunas hanya dapat diberikan lewat tindakan Sahkan Lunas, dan diubah lewat Koreksi / Batalkan Pengesahan.')
                    ->default('menunggu_pembayaran'),

                Forms\Components\FileUpload::make('file_path')
                    ->label('File Bukti Setor Bank BJB')
                    ->disk('local')
                    ->directory('booking-termin-payments')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(20480)
                    ->openable()
                    ->downloadable()
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('catatan')
                    ->label('Catatan Hasil Rekonsiliasi Kasda')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('termin_ke')
                    ->label('Termin')
                    ->formatStateUsing(fn ($state, BookingPayment $record): string => static::terminLabel($record))
                    ->description(fn (BookingPayment $record): string => $record->tahun_ke ?: '-')
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('tahun_ke')
                    ->label('Periode Tahun')
                    ->badge()
                    ->color('info')
                    ->default('-')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('nominal_disetor')
                    ->label('Nominal Disetor')
                    ->money('IDR', locale: 'id')
                    ->placeholder('Rp 0')
                    ->description(fn (BookingPayment $record): ?string => $record->nomor_sts ? 'STS: '.$record->nomor_sts : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('tanggal_jatuh_tempo')
                    ->label('Jatuh Tempo')
                    ->date('d/m/Y')
                    ->badge()
                    ->color(fn (BookingPayment $record): string => match ($record->due_urgency) {
                        'overdue' => 'danger',
                        'warning' => 'warning',
                        default => 'gray',
                    })
                    ->sortable()
                    ->placeholder('Belum Diatur'),

                Tables\Columns\TextColumn::make('kode_pembayaran')
                    ->label('Kode Bayar')
                    ->placeholder('-')
                    ->searchable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('nomor_surat')
                    ->label('No. Surat Pemberitahuan')
                    ->description(fn (BookingPayment $record): ?string => $record->tanggal_surat?->format('d/m/Y'))
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('id_registrasi_skpd')
                    ->label('ID Registrasi SKPD')
                    ->placeholder('-')
                    ->searchable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('nomor_sts')
                    ->label('Nomor STS / NTPD')
                    ->placeholder('-')
                    ->searchable()
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('tanggal_bayar')
                    ->label('Tanggal Setor')
                    ->date('d/m/Y')
                    ->sortable()
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('status_pembayaran')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'lunas' => 'success',
                        'pending_verifikasi', 'kode_diminta' => 'warning',
                        'kode_terbit' => 'info',
                        'ditolak' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'lunas' => 'Lunas Kasda',
                        'pending_verifikasi' => 'Menunggu Verifikasi',
                        'kode_diminta' => 'Minta Surat Pembayaran',
                        'kode_terbit' => 'Surat Pembayaran Terbit',
                        'ditolak' => 'Ditolak / Revisi',
                        default => 'Belum Bayar',
                    }),

                Tables\Columns\TextColumn::make('verifier.name')
                    ->label('Verifikator')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                Tables\Actions\Action::make('terbitkan_kode_bayar')
                    ->label(fn (BookingPayment $record): string => $record->hasIssuedPaymentCode() ? 'Perbarui Surat Pemberitahuan Pembayaran (Kode Billing)' : 'Unggah Surat Pemberitahuan Pembayaran (Kode Billing)')
                    ->icon('heroicon-o-qr-code')
                    ->color('info')
                    ->authorize('issueCode')
                    ->visible(fn (BookingPayment $record): bool => $record->status_pembayaran !== 'lunas')
                    ->form(fn (BookingPayment $record): array => [
                        Forms\Components\TextInput::make('kode_pembayaran')
                            ->label('Kode Pembayaran / Kode Billing')
                            ->default($record->kode_pembayaran)
                            ->placeholder('Contoh: 8801234567890')
                            ->maxLength(100),

                        Forms\Components\TextInput::make('nomor_surat')
                            ->label('Nomor Surat Pemberitahuan Pembayaran')
                            ->required((int) $record->termin_ke === 1)
                            ->default($record->nomor_surat)
                            ->maxLength(100),

                        Forms\Components\DatePicker::make('tanggal_surat')
                            ->label('Tanggal Surat Pemberitahuan Pembayaran')
                            ->required((int) $record->termin_ke === 1)
                            ->default($record->tanggal_surat),

                        Forms\Components\FileUpload::make('kode_bayar_file_path')
                            ->label((int) $record->termin_ke === 1 ? 'Surat Pemberitahuan Pembayaran (PDF/Gambar)' : 'Surat Pemberitahuan Pembayaran (Opsional)')
                            ->required((int) $record->termin_ke === 1)
                            ->disk('local')
                            ->directory('booking-termin-billing')
                            ->default($record->kode_bayar_file_path)
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(10240)
                            ->openable()
                            ->downloadable(),

                        Forms\Components\DatePicker::make('tanggal_jatuh_tempo')
                            ->label('Tanggal Jatuh Tempo (Sesuai PKS)')
                            ->default($record->tanggal_jatuh_tempo),

                        Forms\Components\TextInput::make('nominal_kewajiban')
                            ->label('Nominal Tagihan (Rp)')
                            ->numeric()
                            ->prefix('Rp')
                            ->default(static::expectedAmount($record)),

                        Forms\Components\Textarea::make('catatan')
                            ->label('Catatan untuk Penyewa')
                            ->default($record->catatan)
                            ->rows(2),
                    ])
                    ->action(function (BookingPayment $record, array $data): void {
                        if ((int) $record->termin_ke === 1 && $record->booking?->status !== 'approved') {
                            Notification::make()
                                ->title('Kode Billing Belum Dapat Diterbitkan')
                                ->body('Kode billing setoran pertama hanya dapat diterbitkan selama status permohonan Disetujui Gubernur.')
                                ->danger()
                                ->send();

                            return;
                        }

                        if ((int) $record->termin_ke === 1 && empty($data['kode_bayar_file_path'])) {
                            Notification::make()
                                ->title('Surat Pemberitahuan Pembayaran Belum Diunggah')
                                ->body('Unggah surat pemberitahuan pembayaran untuk menerbitkan kode billing setoran pertama.')
                                ->danger()
                                ->send();

                            return;
                        }

                        if (empty($data['kode_pembayaran']) && empty($data['kode_bayar_file_path'])) {
                            Notification::make()
                                ->title('Kode Billing Belum Diisi')
                                ->body('Harap isi Kode Billing atau unggah Surat Pemberitahuan Pembayaran.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $record->auditAction = 'terbitkan_kode';
                        $record->update([
                            'kode_pembayaran' => $data['kode_pembayaran'] ?? $record->kode_pembayaran,
                            'kode_bayar_file_path' => $data['kode_bayar_file_path'] ?? $record->kode_bayar_file_path,
                            'kode_bayar_file_name' => ! empty($data['kode_bayar_file_path']) ? basename($data['kode_bayar_file_path']) : $record->kode_bayar_file_name,
                            'nomor_surat' => $data['nomor_surat'] ?? $record->nomor_surat,
                            'tanggal_surat' => $data['tanggal_surat'] ?? $record->tanggal_surat,
                            'tanggal_jatuh_tempo' => $data['tanggal_jatuh_tempo'] ?? $record->tanggal_jatuh_tempo,
                            'nominal_kewajiban' => $data['nominal_kewajiban'] ?? $record->nominal_kewajiban,
                            'catatan' => $data['catatan'] ?? $record->catatan,
                            'status_pembayaran' => 'kode_terbit',
                            'kode_diterbitkan_at' => now(),
                        ]);

                        Notification::make()
                            ->title('Surat Pemberitahuan Pembayaran Diunggah')
                            ->body('Surat Pemberitahuan Pembayaran (Kode Billing) untuk '.static::terminLabel($record).' telah tersedia untuk penyewa.')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('lihat_skpd')
                    ->label('Lihat SKPD')
                    ->icon('heroicon-o-document-check')
                    ->color('success')
                    ->url(fn (BookingPayment $record) => $record->skpd_url, true)
                    ->visible(fn (BookingPayment $record) => ! empty($record->skpd_file_path)),

                Tables\Actions\Action::make('lihat_slip')
                    ->label('Lihat Bukti')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->url(fn (BookingPayment $record) => $record->bukti_url, true)
                    ->visible(fn (BookingPayment $record) => ! empty($record->file_path)),

                Tables\Actions\Action::make('verifikasi_lunas')
                    ->label('Sahkan Lunas')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize('verify')
                    ->requiresConfirmation()
                    ->modalHeading('Konfirmasi Pengesahan Setoran Kasda')
                    ->modalDescription('Pastikan dana setoran sewa ini telah benar-benar masuk dan terkonfirmasi pada mutasi Rekening Kas Umum Daerah (RKUD) Bank BJB, lalu unggah SKPD yang diterbitkan Bapenda.')
                    ->visible(fn (BookingPayment $record) => ! in_array($record->status_pembayaran, ['lunas', 'ditolak'], true) && ! empty($record->file_path))
                    ->fillForm(fn (BookingPayment $record): array => [
                        'nominal_disetor' => $record->nominal_disetor ?? static::expectedAmount($record),
                    ])
                    ->form(fn (BookingPayment $record): array => [
                        Forms\Components\TextInput::make('nominal_disetor')
                            ->label('Nominal Disetor (Rp) sesuai mutasi RKUD')
                            ->numeric()
                            ->prefix('Rp')
                            ->required()
                            ->minValue(1)
                            ->live(onBlur: true),

                        Forms\Components\Placeholder::make('pembanding_nominal')
                            ->label('Nominal yang Seharusnya')
                            ->content(function (Forms\Get $get) use ($record): string {
                                $expected = static::expectedAmount($record);

                                if ($expected === null) {
                                    return 'Belum ada nominal kewajiban pada termin ini.';
                                }

                                $text = 'Rp '.number_format($expected, 0, ',', '.');

                                return static::differs($get('nominal_disetor'), $expected)
                                    ? "{$text} — SELISIH dengan nominal disetor, isi catatan selisih di bawah."
                                    : "{$text} — sesuai.";
                            }),

                        Forms\Components\Textarea::make('catatan_selisih')
                            ->label('Catatan Selisih (terlihat oleh penyewa)')
                            ->rows(2)
                            ->required(fn (Forms\Get $get): bool => static::differs($get('nominal_disetor'), static::expectedAmount($record))),

                        Forms\Components\TextInput::make('id_registrasi_skpd')
                            ->label('ID Registrasi SKPD')
                            ->helperText('Tertera pada SKPD dari aplikasi Bapenda. Hanya angka dan tidak boleh sama dengan SKPD setoran lain.')
                            ->required()
                            ->maxLength(50)
                            ->rules(['regex:/^\d+$/'])
                            ->validationMessages(['regex' => 'ID Registrasi hanya boleh berisi angka.'])
                            ->unique(BookingPayment::class, 'id_registrasi_skpd'),
                        Forms\Components\DatePicker::make('tanggal_penetapan_skpd')
                            ->label('Tanggal Penetapan SKPD')
                            ->required()
                            ->maxDate(now()),
                        Forms\Components\FileUpload::make('skpd_file_path')
                            ->label('Berkas SKPD (PDF/Gambar)')
                            ->required(true)
                            ->disk('local')
                            ->directory('booking-skpd')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(10240)
                            ->storeFileNamesIn('skpd_file_name')
                            ->openable()
                            ->downloadable(),
                    ])
                    ->action(function (BookingPayment $record, array $data) {
                        $differs = static::differs($data['nominal_disetor'], static::expectedAmount($record));

                        $record->auditAction = 'sahkan_lunas';
                        $record->auditReason = $differs ? ($data['catatan_selisih'] ?? null) : null;
                        $record->update([
                            'nominal_disetor' => $data['nominal_disetor'],
                            'catatan' => $differs && filled($data['catatan_selisih'] ?? null) ? 'Selisih setoran: '.$data['catatan_selisih'] : $record->catatan,
                            'status_pembayaran' => 'lunas',
                            'verified_by' => Auth::id(),
                            'verified_at' => now(),
                            'id_registrasi_skpd' => $data['id_registrasi_skpd'],
                            'tanggal_penetapan_skpd' => $data['tanggal_penetapan_skpd'],
                            'skpd_file_path' => $data['skpd_file_path'],
                            'skpd_file_name' => $data['skpd_file_name'] ?? basename($data['skpd_file_path']),
                        ]);

                        if ((int) $record->termin_ke === 1) {
                            $record->booking?->update(['nominal_disetor_pertama' => $data['nominal_disetor']]);
                        }

                        Notification::make()
                            ->title($differs ? 'Setoran Disahkan dengan Selisih' : 'Setoran Kasda Disahkan')
                            ->body(static::terminLabel($record).' disahkan lunas'.($differs ? ' dengan catatan selisih nominal.' : '.'))
                            ->color($differs ? 'warning' : 'success')
                            ->send();
                    }),

                Tables\Actions\Action::make('tolak_bukti')
                    ->label('Tolak / Minta Revisi')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize('verify')
                    ->modalHeading('Tolak Bukti Setor / Minta Revisi')
                    ->modalDescription('Penyewa menerima email dan dapat mengunggah ulang bukti setor setelah membaca catatan Anda.')
                    ->visible(fn (BookingPayment $record) => $record->status_pembayaran === 'pending_verifikasi' && ! empty($record->file_path))
                    ->form([
                        Forms\Components\Textarea::make('catatan')
                            ->label('Catatan Penolakan / Revisi (terlihat oleh penyewa)')
                            ->placeholder('Contoh: Bukti setor tidak terbaca, nominal tidak sesuai kode billing, atau bukan setoran ke RKUD.')
                            ->rows(3)
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->action(function (BookingPayment $record, array $data): void {
                        $record->auditAction = 'tolak_bukti';
                        $record->auditReason = $data['catatan'];
                        $record->update([
                            'status_pembayaran' => 'ditolak',
                            'catatan' => $data['catatan'],
                            'verified_by' => null,
                            'verified_at' => null,
                        ]);

                        Notification::make()
                            ->title('Bukti Setor Ditolak')
                            ->body(static::terminLabel($record).' dikembalikan ke penyewa untuk diperbaiki.')
                            ->warning()
                            ->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('koreksi_pengesahan')
                        ->label('Koreksi / Batalkan Pengesahan')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('warning')
                        ->authorize('verify')
                        ->visible(fn (BookingPayment $record): bool => $record->status_pembayaran === 'lunas')
                        ->modalHeading('Koreksi / Batalkan Pengesahan Lunas')
                        ->modalDescription('Setiap koreksi tercatat di riwayat perubahan beserta alasannya.')
                        ->fillForm(fn (BookingPayment $record): array => [
                            'nominal_disetor' => $record->nominal_disetor,
                            'id_registrasi_skpd' => $record->id_registrasi_skpd,
                            'tanggal_penetapan_skpd' => $record->tanggal_penetapan_skpd,
                            'skpd_file_path' => $record->skpd_file_path,
                            'skpd_file_name' => $record->skpd_file_name,
                        ])
                        ->form(fn (BookingPayment $record): array => [
                            Forms\Components\Radio::make('jenis')
                                ->label('Jenis Tindakan')
                                ->options([
                                    'koreksi_nominal' => 'Koreksi nominal disetor (tetap lunas)',
                                    'koreksi_skpd' => 'Ganti data / berkas SKPD (tetap lunas)',
                                    'batalkan' => 'Batalkan pengesahan (kembali menunggu verifikasi)',
                                ])
                                ->default('koreksi_nominal')
                                ->required()
                                ->live(),
                            Forms\Components\TextInput::make('nominal_disetor')
                                ->label('Nominal Disetor yang Benar (Rp)')
                                ->numeric()
                                ->prefix('Rp')
                                ->minValue(1)
                                ->required(fn (Forms\Get $get): bool => $get('jenis') === 'koreksi_nominal')
                                ->visible(fn (Forms\Get $get): bool => $get('jenis') === 'koreksi_nominal'),
                            Forms\Components\Group::make([
                                Forms\Components\TextInput::make('id_registrasi_skpd')
                                    ->label('ID Registrasi SKPD')
                                    ->helperText('Tertera pada SKPD dari aplikasi Bapenda. Hanya angka dan tidak boleh sama dengan SKPD setoran lain.')
                                    ->required(fn (Forms\Get $get): bool => $get('jenis') === 'koreksi_skpd')
                                    ->maxLength(50)
                                    ->rules(['regex:/^\d+$/'])
                                    ->validationMessages(['regex' => 'ID Registrasi hanya boleh berisi angka.'])
                                    ->unique(BookingPayment::class, 'id_registrasi_skpd', ignorable: $record),
                                Forms\Components\DatePicker::make('tanggal_penetapan_skpd')
                                    ->label('Tanggal Penetapan SKPD')
                                    ->required(fn (Forms\Get $get): bool => $get('jenis') === 'koreksi_skpd')
                                    ->maxDate(now()),
                                Forms\Components\FileUpload::make('skpd_file_path')
                                    ->label('Berkas SKPD (PDF/Gambar)')
                                    ->required(false)
                                    ->disk('local')
                                    ->directory('booking-skpd')
                                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                                    ->maxSize(10240)
                                    ->storeFileNamesIn('skpd_file_name')
                                    ->openable()
                                    ->downloadable(),
                            ])->visible(fn (Forms\Get $get): bool => $get('jenis') === 'koreksi_skpd'),
                            Forms\Components\Textarea::make('alasan')
                                ->label('Alasan Koreksi (wajib, tercatat di riwayat)')
                                ->rows(3)
                                ->required()
                                ->minLength(10)
                                ->maxLength(1000),
                        ])
                        ->action(function (BookingPayment $record, array $data): void {
                            $booking = $record->booking;
                            $isFirst = (int) $record->termin_ke === 1;

                            if ($data['jenis'] === 'batalkan' && $isFirst && $booking
                                && ($booking->status === 'contract_signed' || $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_PERJANJIAN_SEWA'))->exists())) {
                                Notification::make()
                                    ->title('Pengesahan Tidak Dapat Dibatalkan')
                                    ->body('PKS sudah dicatat berdasarkan setoran pertama ini. Hapus/koreksi PKS terlebih dahulu, atau gunakan koreksi nominal.')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $record->settlementUnlocked = true;
                            $record->auditReason = $data['alasan'];

                            if ($data['jenis'] === 'koreksi_skpd') {
                                $record->auditAction = 'koreksi_skpd';
                                $record->update([
                                    'id_registrasi_skpd' => $data['id_registrasi_skpd'],
                                    'tanggal_penetapan_skpd' => $data['tanggal_penetapan_skpd'],
                                    'skpd_file_path' => $data['skpd_file_path'] ?? $record->skpd_file_path,
                                    'skpd_file_name' => $data['skpd_file_name'] ?? $record->skpd_file_name,
                                ]);
                            } elseif ($data['jenis'] === 'koreksi_nominal') {
                                $record->auditAction = 'koreksi_nominal';
                                $record->update(['nominal_disetor' => $data['nominal_disetor']]);

                                if ($isFirst) {
                                    $booking?->update(['nominal_disetor_pertama' => $data['nominal_disetor']]);
                                }
                            } else {
                                $record->auditAction = 'batalkan_pengesahan';
                                $record->update([
                                    'status_pembayaran' => 'pending_verifikasi',
                                    'verified_by' => null,
                                    'verified_at' => null,
                                    // SKPD lama dilepas agar ID-nya dapat dipakai ulang; berkas tetap diarsipkan dan tercatat di riwayat.
                                    'id_registrasi_skpd' => null,
                                    'tanggal_penetapan_skpd' => null,
                                    'skpd_file_path' => null,
                                ]);

                                if ($isFirst) {
                                    $booking?->update(['nominal_disetor_pertama' => null]);
                                }
                            }

                            Notification::make()
                                ->title($data['jenis'] === 'batalkan' ? 'Pengesahan Dibatalkan' : 'Setoran Dikoreksi')
                                ->body(static::terminLabel($record).' diperbarui dan tercatat di riwayat perubahan.')
                                ->warning()
                                ->send();
                        }),

                    Tables\Actions\Action::make('riwayat_perubahan')
                        ->label('Riwayat Perubahan')
                        ->icon('heroicon-o-clock')
                        ->color('gray')
                        ->authorize('view')
                        ->modalHeading(fn (BookingPayment $record): string => 'Riwayat Perubahan '.static::terminLabel($record))
                        ->modalContent(fn (BookingPayment $record) => view('filament.booking-payment-audit-log', [
                            'logs' => $record->auditLogs()->with('user')->get(),
                        ]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Tutup'),

                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make(),
                ])->label('Lainnya'),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->label('Catat Setoran Termin'),
            ]);
    }
}
