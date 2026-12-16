<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BookingResource\Pages;
use App\Filament\Resources\BookingResource\RelationManagers;
use App\Models\Booking;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static ?string $recordTitleAttribute = 'kode_booking';

    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationGroup = 'Pelayanan Pemanfaatan';

    protected static ?string $navigationLabel = 'Pengajuan Booking';

    protected static ?string $modelLabel = 'Booking Aset';

    protected static ?string $pluralModelLabel = 'Pengajuan Booking Aset';

    protected static ?int $navigationSort = 1;

    public static function getGloballySearchableAttributes(): array
    {
        return ['kode_booking', 'nama_pemohon', 'nama_instansi', 'nomor_whatsapp', 'asset.nama_objek'];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['asset']);
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Booking $record */
        return [
            'Pemohon' => $record->nama_pemohon,
            'Objek' => $record->asset?->nama_objek ?? '-',
            'Status' => strtoupper($record->status),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::stillOpen()->where(function (Builder $query): void {
            $query->where('status', 'pending')
                ->orWhere(function (Builder $q): void {
                    $q->where('status', 'beauty_contest')
                        ->whereNull('beauty_contest_scheduled_at');
                })
                ->orWhereHas('documents', fn (Builder $dq) => $dq->where('status_verifikasi', 'pending'))
                ->orWhereHas('payments', fn (Builder $pq) => $pq->whereIn('status_pembayaran', ['kode_diminta', 'pending_verifikasi']));
        })->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Jumlah pengajuan, berkas, atau permintaan Surat Pemberitahuan Pembayaran (Kode Billing) yang menunggu tindak lanjut UPTD';
    }

    /**
     * Guardrail: Status PKS Terbit (contract_signed) hanya boleh diaktifkan jika berkas PKS sudah terverifikasi.
     */
    /**
     * Semua label status yang dikenal petugas.
     *
     * @return array<string, string>
     */
    public static function allStatusOptions(): array
    {
        return [
            'pending' => 'Menunggu Tindak Lanjut (Baru Masuk)',
            'contacted' => 'Dihubungi via WhatsApp (arsip)',
            'document_review' => 'Input & Verifikasi Berkas',
            'beauty_contest' => 'Tahap Beauty Contest (Seleksi Terbuka)',
            'field_survey' => 'Survey Lapangan & Penilaian',
            'negotiation' => 'Negosiasi',
            'governor_approval' => 'Proses Persetujuan Gubernur',
            'approved' => 'Disetujui Gubernur (Keputusan Gubernur Terbit)',
            'contract_signed' => 'PKS Ditandatangani & Sewa Aktif',
            'rejected' => 'Dibatalkan / Tidak Memenuhi Syarat',
            'cancelled' => 'Dibatalkan Petugas',
            'expired' => 'Gugur / Melewati Batas Waktu 5 Hari Kerja',
        ];
    }

    /**
     * Status awal yang boleh dipilih saat petugas membuat permohonan secara manual.
     *
     * @var array<int, string>
     */
    public const CREATABLE_STATUSES = ['pending', 'document_review'];

    /**
     * Identitas pemohon wajib selama permohonan masih aktif; permohonan tertutup lama tetap dapat diedit tanpa identitas.
     */
    public static function identityRequired(?string $status): bool
    {
        return ! in_array($status, [...Booking::CLOSED_STATUSES, 'contract_signed'], true);
    }

    /**
     * Pilihan status: status saat ini ditambah tujuan yang diizinkan alur kerja.
     *
     * @return array<string, string>
     */
    public static function statusOptionsFor(?Booking $record): array
    {
        $all = static::allStatusOptions();

        if (! $record || ! $record->exists) {
            // Input manual hanya boleh membuka alur; status lanjutan melewati syarat dokumen/pembayaran.
            return array_intersect_key($all, array_flip(static::CREATABLE_STATUSES));
        }

        $current = $record->getOriginal('status') ?? $record->status;
        $targets = $record->allowedAdminStatusTargets();

        // Selama jendela 5 hari kerja masih berjalan, tujuan yang pasti ditolak model tidak ditawarkan.
        if ($record->isSubmissionWindowOpen()) {
            $targets = array_values(array_diff($targets, Booking::WINDOW_GATED_TARGETS));
        }

        $permitted = array_merge([$current], $targets);

        return array_intersect_key($all, array_flip($permitted));
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Grid::make(12)
                    ->schema([
                        // KOLOM KIRI (8/12): Objek Sewa, Biodata Collapsible, & Beauty Contest
                        Forms\Components\Group::make()
                            ->columnSpan(['default' => 12, 'lg' => 8])
                            ->schema([
                                Forms\Components\Section::make('Ringkasan Objek & Rencana Sewa')
                                    ->description(' Spesifikasi aset BMD, durasi, skema pembayaran, dan rencana usaha pemohon.')
                                    ->icon('heroicon-o-building-office-2')
                                    ->schema([
                                        Forms\Components\TextInput::make('kode_booking')
                                            ->label('Kode Booking')
                                            ->disabled()
                                            ->dehydrated(false),

                                        Forms\Components\Select::make('asset_id')
                                            ->label('Objek Aset BMD')
                                            ->relationship('asset', 'nama_objek')
                                            ->required()
                                            ->searchable()
                                            ->preload(),

                                        Forms\Components\Placeholder::make('unit_terpilih')
                                            ->label('Unit Ruko / Cluster Terpilih')
                                            ->content(fn (?Booking $record): string => $record?->unit_names_text ?? '-')
                                            ->visible(fn (?Booking $record): bool => ! empty($record?->selected_unit_ids) || ! empty($record?->asset_unit_id))
                                            ->columnSpanFull(),

                                        Forms\Components\TextInput::make('durasi_sewa_tahun')
                                            ->label('Rencana Durasi Sewa (Tahun)')
                                            ->numeric()
                                            ->default(1)
                                            ->minValue(1)
                                            ->maxValue(10)
                                            ->suffix('Tahun')
                                            ->live(),

                                        Forms\Components\Select::make('skema_pembayaran')
                                            ->label('Skema Pembayaran')
                                            ->options([
                                                'sekaligus' => 'Dibayar Full Sekaligus di Awal',
                                                'bertahap' => 'Pembayaran Bertahap (Termin Tahunan)',
                                            ])
                                            ->default('sekaligus')
                                            ->required()
                                            ->live()
                                            ->helperText(fn ($get) => $get('skema_pembayaran') === 'bertahap'
                                                ? 'Termin 1 wajib lunas sebelum tanda tangan PKS. Termin ke-2 dst. menggunakan Surat Pemberitahuan Pembayaran (Kode Billing).'
                                                : 'Pelunasan 100% penuh di awal sebelum penandatanganan naskah PKS.'),

                                        Forms\Components\Textarea::make('rencana_peruntukan')
                                            ->label('Rencana Penggunaan / Peruntukan Usaha')
                                            ->placeholder('Jelaskan jenis usaha, konsep bisnis, atau fasilitas yang akan dibangun...')
                                            ->rows(2)
                                            ->columnSpanFull(),

                                        Forms\Components\TextInput::make('luas_diminta')
                                            ->label('Luas Diminta / Disepakati (m²)')
                                            ->numeric()
                                            ->minValue(1)
                                            ->maxValue(fn (?Booking $record): ?float => $record?->asset?->acceptsPartialLease()
                                                ? $record->asset->remainingArea($record->id)
                                                : null)
                                            ->helperText('Sewa sebagian: luas yang diminta pemohon, dapat disesuaikan petugas sesuai hasil penilaian. Tidak boleh melebihi sisa luas objek yang belum disewa.')
                                            ->visible(fn (?Booking $record): bool => filled($record?->luas_diminta)),

                                        Forms\Components\Textarea::make('keterangan_lokasi_sebagian')
                                            ->label('Keterangan Lokasi Bagian yang Disewa')
                                            ->helperText(fn (?Booking $record): ?string => $record?->partialLocationOverlapNotice())
                                            ->rows(2)
                                            ->visible(fn (?Booking $record): bool => filled($record?->luas_diminta)),

                                        Forms\Components\FileUpload::make('proposal_bisnis_path')
                                            ->label('Dokumen Proposal Bisnis / Feasibility Study')
                                            ->disk('local')
                                            ->directory('booking-documents')
                                            ->acceptedFileTypes(['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                                            ->openable()
                                            ->downloadable()
                                            ->helperText('Wajib dilampirkan oleh pemohon jika durasi sewa lebih dari 5 tahun.')
                                            ->columnSpanFull(),
                                    ])->columns(2),

                                Forms\Components\Section::make('Identitas & Kontak Pemohon')
                                    ->description('Klik untuk membuka/menyembunyikan rincian biodata pemohon (dilindungi UU PDP).')
                                    ->icon('heroicon-o-identification')
                                    ->collapsible()
                                    ->collapsed(fn (string $operation): bool => $operation === 'edit')
                                    ->schema([
                                        Forms\Components\Select::make('tipe_pemohon')
                                            ->label('Kategori Pemohon')
                                            ->options([
                                                'perorangan' => 'Perorangan / Pribadi',
                                                'badan_usaha' => 'Badan Usaha / Badan Hukum',
                                            ])
                                            ->default('perorangan')
                                            ->required(),

                                        Forms\Components\TextInput::make('nama_pemohon')
                                            ->label('Nama Lengkap Pemohon / Penanggung Jawab')
                                            ->required()
                                            ->maxLength(255),

                                        Forms\Components\TextInput::make('nama_instansi')
                                            ->label('Nama Badan Usaha / Koperasi / Perorangan')
                                            ->maxLength(255),

                                        Forms\Components\TextInput::make('nik')
                                            ->label('NIK Pemohon (KTP)')
                                            ->helperText('Angka saja (16 digit); titik, spasi, atau strip diabaikan. Dilindungi UU PDP No. 27/2022.')
                                            ->inputMode('numeric')
                                            ->visible(fn (Forms\Get $get): bool => $get('tipe_pemohon') !== 'badan_usaha')
                                            ->required(fn (Forms\Get $get): bool => $get('tipe_pemohon') !== 'badan_usaha' && static::identityRequired($get('status')))
                                            ->rules([fn (): \Closure => Booking::identityLengthRule('nik')])
                                            ->dehydrateStateUsing(fn (?string $state): ?string => Booking::digitsOnly($state))
                                            ->dehydratedWhenHidden(false)
                                            ->validationMessages(['required' => Booking::identityRequiredMessages()['nik.required']]),

                                        Forms\Components\TextInput::make('nib')
                                            ->label('NIB Perusahaan')
                                            ->helperText('Angka saja (13 digit); titik, spasi, atau strip diabaikan. Dilindungi UU PDP No. 27/2022.')
                                            ->inputMode('numeric')
                                            ->visible(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha')
                                            ->required(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha' && static::identityRequired($get('status')))
                                            ->rules([fn (): \Closure => Booking::identityLengthRule('nib')])
                                            ->dehydrateStateUsing(fn (?string $state): ?string => Booking::digitsOnly($state))
                                            ->dehydratedWhenHidden(false)
                                            ->validationMessages(['required' => Booking::identityRequiredMessages()['nib.required']]),

                                        Forms\Components\TextInput::make('npwp')
                                            ->label('NPWP Perusahaan')
                                            ->helperText('Angka saja (15 atau 16 digit); titik, spasi, atau strip diabaikan. Dilindungi UU PDP No. 27/2022.')
                                            ->inputMode('numeric')
                                            ->visible(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha')
                                            ->required(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha' && static::identityRequired($get('status')))
                                            ->rules([fn (): \Closure => Booking::identityLengthRule('npwp')])
                                            ->dehydrateStateUsing(fn (?string $state): ?string => Booking::digitsOnly($state))
                                            ->dehydratedWhenHidden(false)
                                            ->validationMessages(['required' => Booking::identityRequiredMessages()['npwp.required']]),

                                        Forms\Components\TextInput::make('nik_penanggung_jawab')
                                            ->label('NIK Penanggung Jawab')
                                            ->helperText('Angka saja (16 digit); titik, spasi, atau strip diabaikan. Dilindungi UU PDP No. 27/2022.')
                                            ->inputMode('numeric')
                                            ->visible(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha')
                                            ->required(fn (Forms\Get $get): bool => $get('tipe_pemohon') === 'badan_usaha' && static::identityRequired($get('status')))
                                            ->rules([fn (): \Closure => Booking::identityLengthRule('nik_penanggung_jawab')])
                                            ->dehydrateStateUsing(fn (?string $state): ?string => Booking::digitsOnly($state))
                                            ->dehydratedWhenHidden(false)
                                            ->validationMessages(['required' => Booking::identityRequiredMessages()['nik_penanggung_jawab.required']]),

                                        Forms\Components\TextInput::make('nomor_whatsapp')
                                            ->label('Nomor WhatsApp Aktif')
                                            ->required()
                                            ->tel(),

                                        Forms\Components\TextInput::make('email')
                                            ->label('Alamat Email')
                                            ->email()
                                            ->maxLength(255),
                                    ])->columns(2),

                                Forms\Components\Section::make('Pelaksanaan Seleksi Terbuka (Beauty Contest)')
                                    ->icon('heroicon-o-trophy')
                                    ->schema([
                                        Forms\Components\DateTimePicker::make('beauty_contest_scheduled_at')
                                            ->label('Waktu Pelaksanaan Beauty Contest')
                                            ->nullable(),

                                        Forms\Components\TextInput::make('beauty_contest_location')
                                            ->label('Lokasi / Tautan Ruang Virtual')
                                            ->placeholder('Contoh: Ruang Rapat Kantor UPTD Lt. 2 atau link Google Meet')
                                            ->maxLength(255),

                                        Forms\Components\Textarea::make('beauty_contest_notes')
                                            ->label('Petunjuk Materi Paparan Bagi Peminat')
                                            ->rows(2)
                                            ->columnSpanFull(),

                                        Forms\Components\FileUpload::make('beauty_contest_berita_acara_path')
                                            ->label('Scan Dokumen Berita Acara Seleksi / Beauty Contest (.pdf)')
                                            ->disk('local')
                                            ->directory('booking-documents')
                                            ->acceptedFileTypes(['application/pdf'])
                                            ->openable()
                                            ->downloadable()
                                            ->columnSpanFull(),

                                        Forms\Components\Toggle::make('is_beauty_contest_winner')
                                            ->label('Ditetapkan Sebagai Pemenang Beauty Contest')
                                            ->inline(false),
                                    ])
                                    ->columns(2)
                                    ->collapsed(fn (?Booking $record) => $record?->status !== 'beauty_contest' && ! $record?->beauty_contest_scheduled_at)
                                    ->visible(fn (?Booking $record) => $record?->status === 'beauty_contest' || $record?->beauty_contest_scheduled_at !== null || $record?->is_beauty_contest_winner),
                            ]),

                        // KOLOM KANAN (4/12): Panel Kendali Verifikator UPTD
                        Forms\Components\Group::make()
                            ->columnSpan(['default' => 12, 'lg' => 4])
                            ->schema([
                                Forms\Components\Section::make('Nilai Sewa Sesuai PKS')
                                    ->description('Diisi petugas sesuai hasil penilaian dan perjanjian. Wajib sebelum PKS ditandatangani.')
                                    ->icon('heroicon-o-banknotes')
                                    ->visible(fn (?Booking $record): bool => in_array($record?->status, ['negotiation', 'governor_approval', 'approved', 'contract_signed'], true))
                                    ->schema([
                                        Forms\Components\Placeholder::make('estimasi_tarif_referensi')
                                            ->label('Estimasi Tarif Tahunan (Referensi Katalog)')
                                            ->content(fn (?Booking $record): string => $record?->estimatedAnnualTariff() !== null
                                                ? 'Rp '.number_format($record->estimatedAnnualTariff(), 0, ',', '.')
                                                : 'Belum ditetapkan pada aset'),

                                        Forms\Components\TextInput::make('nilai_sewa_tahunan')
                                            ->label('Tarif Sewa per Tahun (Rp) — dasar 100%')
                                            ->numeric()
                                            ->minValue(1)
                                            ->prefix('Rp')
                                            ->live(onBlur: true)
                                            ->disabled(fn (?Booking $record): bool => $record?->status === 'contract_signed')
                                            ->afterStateUpdated(function (Forms\Set $set, Forms\Get $get, mixed $state, ?Booking $record): void {
                                                $set('total_nilai_sewa', filled($state) && $record ? $record->contractTotalValue((float) $state) : null);
                                            })
                                            ->helperText('Isi tarif dasar per tahun (100%), bukan nilai yang sudah dikali faktor. Untuk pembayaran bertahap, sistem mengalikan faktor penyesuaian otomatis.'),

                                        Forms\Components\Placeholder::make('faktor_penyesuaian_pembayaran')
                                            ->label('Faktor Penyesuaian Pembayaran')
                                            ->content(function (Forms\Get $get, ?Booking $record): string {
                                                if (! $record) {
                                                    return '-';
                                                }

                                                $factor = $record->paymentFactor();
                                                $percent = rtrim(rtrim(number_format($factor * 100, 2, ',', '.'), '0'), ',').'%';

                                                if ($record->skema_pembayaran !== 'bertahap') {
                                                    return "Dibayar sekaligus: {$percent} (tanpa penyesuaian).";
                                                }

                                                $annual = filled($get('nilai_sewa_tahunan')) ? (float) $get('nilai_sewa_tahunan') : null;
                                                $termin = $record->installmentAmount($annual);

                                                return "Dibayar per tahun ({$record->durasi_sewa_tahun} tahun): tarif × {$percent}".($termin !== null ? ' = Rp '.number_format($termin, 0, ',', '.').' per termin.' : '.');
                                            }),

                                        Forms\Components\Placeholder::make('nominal_setoran_pertama')
                                            ->label('Setoran Pertama Penyewa')
                                            ->content(function (Forms\Get $get, ?Booking $record): string {
                                                if (! $record) {
                                                    return '-';
                                                }

                                                $annual = filled($get('nilai_sewa_tahunan')) ? (float) $get('nilai_sewa_tahunan') : null;
                                                $expected = $record->skema_pembayaran === 'bertahap'
                                                    ? $record->installmentAmount($annual)
                                                    : (filled($get('total_nilai_sewa')) ? (float) $get('total_nilai_sewa') : ($annual !== null ? $record->contractTotalValue($annual) : null));

                                                if ($expected === null) {
                                                    return 'Nilai sewa belum diisi: penyewa belum dapat mengunggah bukti setor.';
                                                }

                                                $text = 'Harus disetor Rp '.number_format($expected, 0, ',', '.');
                                                $deposited = $record->payments()->where('termin_ke', 1)->where('status_pembayaran', 'lunas')->value('nominal_disetor');

                                                if ($deposited === null) {
                                                    return $text.'; belum ada setoran yang disahkan.';
                                                }

                                                $differs = abs((float) $deposited - $expected) > 0.5;

                                                return $text.'; tercatat disetor Rp '.number_format((float) $deposited, 0, ',', '.').($differs ? ' — SELISIH, periksa kembali.' : ' — sesuai.');
                                            }),

                                        Forms\Components\TextInput::make('total_nilai_sewa')
                                            ->label('Total Nilai Sewa Kontrak (Rp)')
                                            ->numeric()
                                            ->minValue(1)
                                            ->prefix('Rp')
                                            ->disabled(fn (?Booking $record): bool => $record?->status === 'contract_signed')
                                            ->helperText('Terisi otomatis (per tahun × durasi × faktor penyesuaian) dan dapat diubah bila nilai kontrak berbeda.'),
                                    ]),

                                Forms\Components\Section::make('Panel Kendali Verifikator UPTD')
                                    ->description('Kelola tahapan progres, petugas PIC, dan catatan resmi.')
                                    ->icon('heroicon-o-shield-check')
                                    ->schema([
                                        Forms\Components\Placeholder::make('ringkasan_kelengkapan')
                                            ->label('Kelengkapan Berkas Wajib Pemohon')
                                            ->visible(fn (?Booking $record): bool => $record !== null)
                                            ->content(function (?Booking $record): string {
                                                if (! $record) {
                                                    return '-';
                                                }
                                                $stats = $record->getCompletenessStats();

                                                return "{$stats['total_terunggah']} dari {$stats['total_wajib']} berkas wajib ({$stats['persentase']}%)";
                                            }),

                                        Forms\Components\Select::make('status')
                                            ->label('Status Tahapan Proses')
                                            ->options(fn (?Booking $record): array => static::statusOptionsFor($record))
                                            ->required()
                                            ->live()
                                            ->default('pending')
                                            ->helperText('"Disetujui Gubernur" mewajibkan Keputusan Gubernur terverifikasi (nomor & tanggal terisi). "PKS Ditandatangani" mewajibkan PKS terverifikasi dan uang sewa lunas.'),

                                        Forms\Components\Select::make('petugas_uptd_id')
                                            ->label('Petugas Verifikator UPTD')
                                            ->relationship('petugasUptd', 'name', fn ($query) => $query->where('role', 'admin'))
                                            ->searchable()
                                            ->preload()
                                            ->default(fn () => Auth::id()),

                                        Forms\Components\Textarea::make('catatan_admin')
                                            ->label('Catatan Hasil Koordinasi / Survey Lapangan')
                                            ->rows(4),

                                        Forms\Components\Textarea::make('alasan_penolakan')
                                            ->label('Alasan Penolakan (Jika Ditolak / Batal)')
                                            ->visible(fn (Forms\Get $get) => in_array($get('status'), ['rejected', 'expired']))
                                            ->required(fn (Forms\Get $get) => in_array($get('status'), ['rejected', 'expired']))
                                            ->minLength(10)
                                            ->helperText('Alasan ini dikirim ke pemohon lewat email dan ditampilkan di portal.')
                                            ->rows(2),

                                        Forms\Components\DateTimePicker::make('tanggal_booking')
                                            ->label('Waktu Booking Masuk')
                                            ->disabled()
                                            ->dehydrated(false),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['asset', 'assetUnit']))
            ->columns([
                Tables\Columns\TextColumn::make('kode_booking')
                    ->label('Kode Booking')
                    ->weight('bold')
                    ->copyable()
                    ->description(function (Booking $record): string {
                        $tgl = $record->created_at ? $record->created_at->format('d/m/Y') : '-';
                        $skema = $record->skema_pembayaran === 'bertahap' ? 'Termin' : 'Full';

                        return "{$tgl} • {$record->durasi_sewa_tahun} Thn ({$skema})";
                    })
                    ->searchable(),

                Tables\Columns\TextColumn::make('asset.nama_objek')
                    ->label('Objek Aset')
                    ->wrap()
                    ->limit(42)
                    ->tooltip(fn (Booking $record): ?string => $record->asset?->nama_objek)
                    ->description(function (Booking $record): string {
                        $unitNames = $record->unit_names_text;

                        $partial = $record->luas_diminta ? 'Sebagian · '.rtrim(rtrim(number_format((float) $record->luas_diminta, 2, ',', '.'), '0'), ',').' m² • ' : '';

                        return $partial.($unitNames ? 'Unit: '.$unitNames.' • ' : '').($record->asset?->kabupaten_kota ?? '-');
                    })
                    ->searchable(),

                Tables\Columns\TextColumn::make('nama_pemohon')
                    ->label('Pemohon')
                    ->weight('medium')
                    ->wrap()
                    ->description(function (Booking $record): string {
                        $kategori = $record->isBadanUsaha() ? ($record->nama_instansi ?: 'Badan Usaha') : 'Perorangan';

                        return "{$kategori} • {$record->nomor_whatsapp}";
                    })
                    ->searchable(),

                Tables\Columns\TextColumn::make('tipe_pemohon')
                    ->label('Tipe')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'badan_usaha' => 'info',
                        default => 'success',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'badan_usaha' => 'Badan Usaha',
                        default => 'Perorangan',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning',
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
                        default => 'secondary',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'Pending',
                        'document_review' => 'Verif Berkas',
                        'beauty_contest' => 'Beauty Contest',
                        'field_survey' => 'Survei',
                        'negotiation' => 'Negosiasi',
                        'governor_approval' => 'Persetujuan Gubernur',
                        'approved' => 'Disetujui Gubernur',
                        'contract_signed' => 'PKS Terbit',
                        'rejected' => 'Ditolak',
                        'expired' => 'Gugur',
                        'cancelled' => 'Dibatalkan',
                        default => $state,
                    }),

                Tables\Columns\TextColumn::make('batas_pks')
                    ->label('Batas PKS')
                    ->state(function (Booking $record): ?string {
                        if ($record->status === 'contract_signed' || in_array($record->status, Booking::CLOSED_STATUSES, true)) {
                            return null;
                        }

                        $deadline = $record->signingDeadline();

                        if (! $deadline) {
                            return null;
                        }

                        $daysLeft = (int) now()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false);
                        $note = $daysLeft < 0 ? 'lewat '.abs($daysLeft).' hari' : ($daysLeft === 0 ? 'hari ini' : "sisa {$daysLeft} hari");

                        return $deadline->format('d/m/Y').' ('.$note.')';
                    })
                    ->placeholder('-')
                    ->wrap(false)
                    ->color(function (Booking $record): ?string {
                        if ($record->isSigningDeadlineLapsed()) {
                            return 'danger';
                        }

                        $deadline = $record->signingDeadline();

                        return $deadline && now()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false) <= Booking::SIGNING_WARNING_DAYS
                            ? 'warning'
                            : null;
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('documents_count')
                    ->counts('documents')
                    ->label('Berkas')
                    ->badge()
                    ->suffix(' Dok')
                    ->color(fn ($state) => $state > 0 ? 'success' : 'gray'),

                Tables\Columns\TextColumn::make('tanggal_booking')
                    ->label('Tgl Booking')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('nomor_whatsapp')
                    ->label('No. WhatsApp')
                    ->copyable()
                    ->icon('heroicon-m-phone')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('durasi_sewa_tahun')
                    ->label('Durasi Sewa')
                    ->formatStateUsing(fn ($state) => $state.' Tahun')
                    ->alignCenter()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('skema_pembayaran')
                    ->label('Skema Bayar')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'sekaligus' => 'success',
                        'bertahap' => 'info',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'sekaligus' => 'Full Sekaligus',
                        'bertahap' => 'Bertahap / Termin',
                        default => ucfirst($state ?? '-'),
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('tipe_pemohon')
                    ->label('Kategori Pemohon')
                    ->options([
                        'perorangan' => 'Perorangan / Pribadi',
                        'badan_usaha' => 'Badan Usaha / Badan Hukum',
                    ]),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Filter Status')
                    ->options([
                        'pending' => 'Pending (Menunggu Tindak Lanjut)',
                        'document_review' => 'Verifikasi Berkas',
                        'beauty_contest' => 'Tahap Beauty Contest (Seleksi Terbuka)',
                        'field_survey' => 'Survey Lapangan',
                        'negotiation' => 'Negosiasi',
                        'governor_approval' => 'Proses Persetujuan Gubernur',
                        'approved' => 'Disetujui Gubernur',
                        'contract_signed' => 'PKS Terbit',
                        'rejected' => 'Ditolak',
                        'cancelled' => 'Dibatalkan Petugas',
                        'expired' => 'Gugur (Batas Waktu)',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('jadwalkan_beauty_contest')
                    ->label('Jadwalkan Seleksi')
                    ->tooltip('Jadwalkan Beauty Contest untuk seluruh pemohon pada objek ini')
                    ->icon('heroicon-o-calendar-days')
                    ->color('purple')
                    ->iconButton()
                    ->visible(fn (Booking $record): bool => $record->status === 'beauty_contest')
                    ->form([
                        Forms\Components\DateTimePicker::make('beauty_contest_scheduled_at')
                            ->label('Waktu Pelaksanaan Beauty Contest')
                            ->required()
                            ->default(now()->addWeekdays(2)->setTime(9, 30)),

                        Forms\Components\TextInput::make('beauty_contest_location')
                            ->label('Tempat / Tautan Virtual Meet')
                            ->required()
                            ->default('Ruang Rapat Kantor UPTD Pengamanan & Pemanfaatan Aset, Jl. Ciliwung No. 11 Bandung')
                            ->helperText('Dapat diisi alamat ruangan fisik atau tautan Google Meet / Zoom'),

                        Forms\Components\Textarea::make('beauty_contest_notes')
                            ->label('Petunjuk Materi Paparan Bagi Peminat')
                            ->default('Peserta menyiapkan materi paparan rencana usaha, kesiapan modal, konsep penataan aset, dan estimasi dampak ekonomi/PAD (durasi paparan 30 menit).')
                            ->rows(3),
                    ])
                    ->action(function (Booking $record, array $data) {
                        $count = $record->scheduleBeautyContest(
                            Carbon::parse($data['beauty_contest_scheduled_at']),
                            $data['beauty_contest_location'],
                            $data['beauty_contest_notes']
                        );

                        Notification::make()
                            ->title('Jadwal Beauty Contest Berhasil Ditetapkan')
                            ->body("Jadwal telah disimpan dan disinkronkan ke {$count} pemohon yang bersaing pada objek aset ini.")
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('kirim_undangan_wa')
                    ->label('Undangan WA')
                    ->tooltip('Kirim Surat Undangan Beauty Contest via WhatsApp')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->iconButton()
                    ->visible(fn (Booking $record): bool => $record->status === 'beauty_contest' && $record->isBeautyContestScheduled())
                    ->url(fn (Booking $record): string => $record->beauty_contest_whatsapp_url, true),

                Tables\Actions\Action::make('tetapkan_pemenang_bc')
                    ->label('Tetapkan Pemenang')
                    ->tooltip('Tetapkan pemohon ini sebagai pemenang Beauty Contest')
                    ->icon('heroicon-o-trophy')
                    ->color('warning')
                    ->iconButton()
                    ->visible(fn (Booking $record): bool => $record->status === 'beauty_contest')
                    ->requiresConfirmation()
                    ->modalHeading('Tetapkan Pemenang Seleksi Beauty Contest')
                    ->modalDescription(fn (Booking $record) => "Apakah Anda yakin ingin menetapkan {$record->nama_pemohon} sebagai pemenang sewa objek ini? Peminat pesaing lainnya akan otomatis dialihkan ke status ditolak.")
                    ->form([
                        Forms\Components\FileUpload::make('beauty_contest_berita_acara_path')
                            ->label('Unggah Berita Acara Seleksi / Beauty Contest (.pdf)')
                            ->required()
                            ->helperText('Wajib dilampirkan; dapat dilihat oleh seluruh peserta seleksi sebagai dasar penetapan.')
                            ->disk('local')
                            ->directory('booking-documents')
                            ->acceptedFileTypes(['application/pdf'])
                            ->downloadable(),

                        Forms\Components\Textarea::make('catatan_admin')
                            ->label('Catatan Penetapan Hasil Evaluasi UPTD')
                            ->placeholder('Contoh: Berdasarkan hasil evaluasi tim penilai, proposal usaha dan kesiapan finansial dinilai paling layak dan berdaya guna tinggi bagi PAD Jabar.')
                            ->rows(2),
                    ])
                    ->action(function (Booking $record, array $data) {
                        $record->awardBeautyContestWinner(
                            $data['beauty_contest_berita_acara_path'] ?? null,
                            $data['catatan_admin'] ?? null
                        );

                        Notification::make()
                            ->title('Pemenang Beauty Contest Ditetapkan')
                            ->body("{$record->nama_pemohon} berhasil ditetapkan sebagai pemenang sewa objek ini.")
                            ->success()
                            ->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('update_status')
                        ->label('Ubah Status')
                        ->icon('heroicon-o-arrow-path')
                        ->color('primary')
                        ->form([
                            Forms\Components\Select::make('status')
                                ->label('Pilih Status Baru')
                                ->options(fn (Booking $record): array => array_diff_key(
                                    static::statusOptionsFor($record),
                                    [$record->status => true]
                                ))
                                ->live()
                                ->required(),

                            Forms\Components\Textarea::make('alasan_penolakan')
                                ->label('Alasan Penolakan')
                                ->helperText('Alasan ini dikirim ke pemohon lewat email dan ditampilkan di portal.')
                                ->visible(fn (Forms\Get $get): bool => in_array($get('status'), ['rejected', 'expired'], true))
                                ->required(fn (Forms\Get $get): bool => in_array($get('status'), ['rejected', 'expired'], true))
                                ->minLength(10)
                                ->rows(2),

                            Forms\Components\Textarea::make('catatan_admin')
                                ->label('Catatan Petugas UPTD')
                                ->rows(2),
                        ])
                        ->visible(fn (Booking $record): bool => $record->allowedAdminStatusTargets() !== [])
                        ->action(function (Booking $record, array $data) {
                            if (! $record->canAdminTransitionTo($data['status'])) {
                                Notification::make()
                                    ->title('Perpindahan Status Tidak Diizinkan')
                                    ->body("Status \"{$record->status_label}\" tidak dapat langsung diubah ke status yang dipilih.")
                                    ->danger()
                                    ->send();

                                return;
                            }

                            if ($blockReason = $record->transitionBlockReason($data['status'])) {
                                Notification::make()
                                    ->title('Syarat Perpindahan Status Belum Terpenuhi')
                                    ->body($blockReason)
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $record->update([
                                'status' => $data['status'],
                                'catatan_admin' => $data['catatan_admin'] ? ($record->catatan_admin."\n".now()->format('d/m/Y H:i').': '.$data['catatan_admin']) : $record->catatan_admin,
                                'petugas_uptd_id' => Auth::id(),
                                'alasan_penolakan' => filled($data['alasan_penolakan'] ?? null) ? $data['alasan_penolakan'] : $record->alasan_penolakan,
                            ]);

                            // Sinkronkan status aset dan deadline secara cerdas
                            $record->asset?->syncBookingStatus();

                            Notification::make()
                                ->title('Status Berhasil Diperbarui')
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\EditAction::make()
                        ->label('Detail & Input Berkas')
                        ->icon('heroicon-o-document-text'),
                ])
                    ->tooltip('Pilihan Tindakan')
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\DocumentsRelationManager::class,
            RelationManagers\TerminPaymentsRelationManager::class,
            RelationManagers\StatusHistoriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookings::route('/'),
            'create' => Pages\CreateBooking::route('/create'),
            'edit' => Pages\EditBooking::route('/{record}/edit'),
        ];
    }
}
