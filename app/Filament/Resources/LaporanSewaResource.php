<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LaporanSewaResource\Pages;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Laporan pencarian data sewa (aktif maupun berakhir, tahun berjalan maupun sebelumnya). Hanya baca.
 * Berbeda dari "Rekap Sewa & PKS" yang dipakai untuk mengelola data dan memantau perpanjangan.
 */
class LaporanSewaResource extends Resource
{
    protected static ?string $model = AssetPemanfaatan::class;

    protected static ?string $slug = 'laporan-sewa';

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationGroup = 'Manajemen BMD';

    protected static ?string $navigationLabel = 'Laporan Sewa';

    protected static ?string $modelLabel = 'Laporan Sewa';

    protected static ?string $pluralModelLabel = 'Laporan Data Sewa BMD';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canSeeValues(): bool
    {
        return (bool) Auth::user()?->canViewLeaseReportValues();
    }

    private static function area(mixed $state): string
    {
        return $state === null || $state === '' || (float) $state <= 0 ? '—' : rtrim(rtrim(number_format((float) $state, 2, ',', '.'), '0'), ',').' m²';
    }

    private static function rupiah(mixed $state): string
    {
        return $state === null || $state === '' ? '—' : 'Rp '.number_format((float) $state, 0, ',', '.');
    }

    /**
     * @return array<string, string>
     */
    private static function yearOptions(): array
    {
        $first = AssetPemanfaatan::query()->min('tanggal_awal');
        $last = AssetPemanfaatan::query()->max('tanggal_akhir');
        $from = $first ? Carbon::parse($first)->year : now()->year;
        $to = max($last ? Carbon::parse($last)->year : now()->year, now()->year);

        return collect(range($to, min($from, now()->year)))->mapWithKeys(fn (int $year): array => [(string) $year => (string) $year])->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['asset', 'booking']))
            ->defaultSort('tanggal_awal', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('asset.nama_objek')
                    ->label('Objek Sewa')
                    ->searchable()
                    ->weight('bold')
                    ->wrap()
                    ->extraHeaderAttributes(['style' => 'min-width: 14rem'])
                    ->description(fn (AssetPemanfaatan $record): string => collect([$record->asset?->kabupaten_kota, $record->asset?->bentuk_objek])->filter()->implode(' • '))
                    ->summarize(Tables\Columns\Summarizers\Count::make()->label('Jumlah kontrak')),

                Tables\Columns\TextColumn::make('nama_mitra')
                    ->label('Penyewa')
                    ->searchable()
                    ->wrap()
                    ->extraHeaderAttributes(['style' => 'min-width: 12rem'])
                    ->description(fn (AssetPemanfaatan $record): ?string => $record->jenis_mitra),

                Tables\Columns\TextColumn::make('peruntukan')
                    ->label('Peruntukan')
                    ->state(fn (AssetPemanfaatan $record): ?string => $record->peruntukan)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                        ->whereHas('booking', fn (Builder $b) => $b->where('rencana_peruntukan', 'ilike', "%{$search}%"))
                        ->orWhere('jenis_pemanfaatan', 'ilike', "%{$search}%")))
                    ->wrap()
                    ->limit(50)
                    ->tooltip(fn (AssetPemanfaatan $record): ?string => $record->peruntukan)
                    ->extraHeaderAttributes(['style' => 'min-width: 10rem']),

                Tables\Columns\TextColumn::make('asset.luas_tanah')
                    ->label('Luas Tanah')
                    ->formatStateUsing(fn ($state): string => static::area($state))
                    ->alignEnd()
                    ->extraHeaderAttributes(['style' => 'min-width: 6.5rem'])
                    ->toggleable(),

                Tables\Columns\TextColumn::make('asset.luas_bangunan')
                    ->label('Luas Bangunan')
                    ->formatStateUsing(fn ($state): string => static::area($state))
                    ->alignEnd()
                    ->extraHeaderAttributes(['style' => 'min-width: 6.5rem'])
                    ->toggleable(),

                Tables\Columns\TextColumn::make('luas_disewa')
                    ->label('Luas Disewa')
                    ->state(fn (AssetPemanfaatan $record): ?float => $record->luas_disewa)
                    ->formatStateUsing(fn ($state): string => static::area($state))
                    ->alignEnd()
                    ->extraHeaderAttributes(['style' => 'min-width: 6.5rem'])
                    ->toggleable(),

                Tables\Columns\TextColumn::make('tanggal_awal')
                    ->label('Masa Sewa')
                    ->date('d/m/Y')
                    ->sortable()
                    ->extraHeaderAttributes(['style' => 'min-width: 8.5rem'])
                    ->description(fn (AssetPemanfaatan $record): string => 's.d. '.($record->tanggal_akhir?->format('d/m/Y') ?? '—').($record->jangka_waktu_tahun ? " · {$record->jangka_waktu_tahun} thn" : '')),

                Tables\Columns\TextColumn::make('status_laporan')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AssetPemanfaatan::REPORT_STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'aktif' => 'success',
                        'akan_berakhir' => 'warning',
                        'berakhir' => 'gray',
                        default => 'info',
                    }),

                Tables\Columns\TextColumn::make('nomor_perjanjian')
                    ->label('Nomor PKS')
                    ->searchable()
                    ->extraHeaderAttributes(['style' => 'min-width: 10rem'])
                    ->toggleable(),

                Tables\Columns\TextColumn::make('nomor_kepgub')
                    ->label('Nomor Kepgub')
                    ->searchable()
                    ->extraHeaderAttributes(['style' => 'min-width: 11rem'])
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('mekanisme_pembayaran')
                    ->label('Skema Bayar')
                    ->extraHeaderAttributes(['style' => 'min-width: 9rem'])
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('asal_data_label')
                    ->label('Asal Data')
                    ->extraHeaderAttributes(['style' => 'min-width: 8rem'])
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('kontak_mitra')
                    ->label('Kontak Penyewa')
                    ->extraHeaderAttributes(['style' => 'min-width: 11rem'])
                    ->visible(fn (): bool => static::canSeeValues())
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->wrap()
                    ->limit(80)
                    ->tooltip(fn (AssetPemanfaatan $record): ?string => $record->keterangan)
                    ->extraHeaderAttributes(['style' => 'min-width: 14rem'])
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('besaran_sewa_tahunan')
                    ->label('Tarif Dasar / Tahun (100%)')
                    ->visible(fn (): bool => static::canSeeValues())
                    ->formatStateUsing(fn ($state): string => static::rupiah($state))
                    ->alignEnd()
                    ->sortable()
                    ->extraHeaderAttributes(['style' => 'min-width: 9rem'])
                    ->summarize(
                        Tables\Columns\Summarizers\Count::make()->label('Kontrak tanpa nilai')->query(fn (\Illuminate\Database\Query\Builder $query) => $query->whereNull('besaran_sewa_tahunan')),
                    ),

                Tables\Columns\TextColumn::make('bayar_per_tahun')
                    ->label('Bayar / Tahun')
                    ->state(fn (AssetPemanfaatan $record): ?float => $record->bayar_per_tahun)
                    ->visible(fn (): bool => static::canSeeValues())
                    ->formatStateUsing(fn ($state): string => static::rupiah($state))
                    ->alignEnd()
                    ->tooltip('Hanya untuk pembayaran bertahap: tarif dasar × faktor penyesuaian.')
                    ->extraHeaderAttributes(['style' => 'min-width: 9rem']),

                Tables\Columns\TextColumn::make('total_sewa')
                    ->label('Total Nilai Kontrak')
                    ->visible(fn (): bool => static::canSeeValues())
                    ->formatStateUsing(fn ($state): string => static::rupiah($state))
                    ->alignEnd()
                    ->sortable()
                    ->extraHeaderAttributes(['style' => 'min-width: 9.5rem'])
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total seluruh periode kontrak')->formatStateUsing(fn ($state): string => static::rupiah($state))),
            ])
            ->filters([
                Tables\Filters\Filter::make('periode')
                    ->label('Tahun')
                    ->form([
                        Forms\Components\Select::make('tahun')
                            ->label('Kontrak aktif pada tahun')
                            ->options(fn (): array => static::yearOptions())
                            ->default((string) now()->year)
                            ->placeholder('Semua tahun'),
                        Forms\Components\Toggle::make('sertakan_tanpa_tanggal')
                            ->label('Sertakan kontrak tanpa tanggal')
                            ->helperText('Data impor dalam proses sering belum bertanggal dan tersembunyi saat tahun dipilih.'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['tahun'] ?? null)) {
                            return $query;
                        }

                        return $query->where(fn (Builder $q) => $q
                            ->where(fn (Builder $q) => $q->aktifPadaTahun((int) $data['tahun']))
                            ->when($data['sertakan_tanpa_tanggal'] ?? false, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('tanggal_awal')->orWhereNull('tanggal_akhir'))));
                    })
                    ->indicateUsing(function (array $data): array {
                        if (blank($data['tahun'] ?? null)) {
                            return [];
                        }

                        return ['Tahun '.$data['tahun'].(($data['sertakan_tanpa_tanggal'] ?? false) ? ' (+ tanpa tanggal)' : '')];
                    }),

                Tables\Filters\SelectFilter::make('status_laporan')
                    ->label('Status')
                    ->options(AssetPemanfaatan::REPORT_STATUSES)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->statusLaporan($data['value']) : $query),

                Tables\Filters\SelectFilter::make('kabupaten_kota')
                    ->label('Kabupaten/Kota')
                    ->options(fn (): array => Asset::query()->whereNotNull('kabupaten_kota')->distinct()->orderBy('kabupaten_kota')->pluck('kabupaten_kota', 'kabupaten_kota')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereHas('asset', fn (Builder $a) => $a->where('kabupaten_kota', $data['value'])) : $query),

                Tables\Filters\SelectFilter::make('bentuk_objek')
                    ->label('Jenis Objek')
                    ->options(fn (): array => Asset::query()->whereNotNull('bentuk_objek')->distinct()->orderBy('bentuk_objek')->pluck('bentuk_objek', 'bentuk_objek')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereHas('asset', fn (Builder $a) => $a->where('bentuk_objek', $data['value'])) : $query),

                Tables\Filters\SelectFilter::make('asal_data')
                    ->label('Asal Data')
                    ->options(['aplikasi' => 'Aplikasi', 'impor' => 'Impor Excel'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'aplikasi' => $query->whereNotNull('booking_id'),
                        'impor' => $query->whereNull('booking_id'),
                        default => $query,
                    }),

                Tables\Filters\Filter::make('rentang')
                    ->label('Rentang Tanggal')
                    ->form([
                        Forms\Components\DatePicker::make('dari')->label('Masa sewa beririsan dari'),
                        Forms\Components\DatePicker::make('sampai')->label('Sampai'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, string $date) => $q->whereDate('tanggal_akhir', '>=', $date))
                        ->when($data['sampai'] ?? null, fn (Builder $q, string $date) => $q->whereDate('tanggal_awal', '<=', $date)))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        ($data['dari'] ?? null) ? 'Dari '.Carbon::parse($data['dari'])->format('d/m/Y') : null,
                        ($data['sampai'] ?? null) ? 'Sampai '.Carbon::parse($data['sampai'])->format('d/m/Y') : null,
                    ])),
            ])
            ->filtersFormColumns(3)
            ->actions([
                Tables\Actions\Action::make('buka_kontrak')
                    ->label('Buka')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->iconButton()
                    ->tooltip('Buka data kontrak di Rekap Sewa & PKS')
                    ->url(fn (AssetPemanfaatan $record): string => AssetPemanfaatanResource::getUrl('edit', ['record' => $record])),
            ])
            ->bulkActions([])
            ->emptyStateHeading('Tidak ada data sewa untuk filter ini')
            ->emptyStateDescription('Coba pilih tahun lain atau hapus filter. Kontrak tanpa tanggal hanya muncul bila "Sertakan kontrak tanpa tanggal" diaktifkan.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLaporanSewa::route('/'),
        ];
    }
}
