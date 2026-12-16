<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LaporanSetoranResource\Pages;
use App\Models\Asset;
use App\Models\BookingPayment;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Laporan setoran uang sewa per penyewa. Hanya baca; datanya dikelola di tab Pelunasan Uang Sewa pada tiap pengajuan.
 */
class LaporanSetoranResource extends Resource
{
    protected static ?string $model = BookingPayment::class;

    protected static ?string $slug = 'laporan-setoran';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Manajemen BMD';

    protected static ?string $navigationLabel = 'Laporan Setoran';

    protected static ?string $modelLabel = 'Laporan Setoran';

    protected static ?string $pluralModelLabel = 'Laporan Setoran Uang Sewa';

    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool
    {
        return false;
    }

    private static function rupiah(mixed $state): string
    {
        return $state === null || $state === '' ? '—' : 'Rp '.number_format((float) $state, 0, ',', '.');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['booking.asset', 'booking.assetUnit']))
            ->defaultSort('tanggal_bayar', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('booking.nama_pemohon')
                    ->label('Penyewa')
                    ->description(fn (BookingPayment $record): ?string => $record->booking?->kode_booking)
                    ->searchable(['bookings.nama_pemohon', 'bookings.kode_booking'], isIndividual: false)
                    ->wrap(),
                Tables\Columns\TextColumn::make('booking.asset.nama_objek')
                    ->label('Objek Sewa')
                    ->description(fn (BookingPayment $record): ?string => $record->booking?->unit_names_text)
                    ->wrap(),
                Tables\Columns\TextColumn::make('termin_ke')
                    ->label('Termin')
                    ->formatStateUsing(fn ($state, BookingPayment $record): string => 'Ke-'.$state.($record->tahun_ke ? ' ('.$record->tahun_ke.')' : ''))
                    ->sortable(),
                Tables\Columns\TextColumn::make('nominal_kewajiban')
                    ->label('Kewajiban')
                    ->formatStateUsing(fn ($state): string => static::rupiah($state))
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total kewajiban')->formatStateUsing(fn ($state): string => static::rupiah($state))),
                Tables\Columns\TextColumn::make('nominal_disetor')
                    ->label('Disetor')
                    ->formatStateUsing(fn ($state, BookingPayment $record): string => $record->status_pembayaran === 'lunas' ? static::rupiah($state) : '—')
                    ->summarize(Tables\Columns\Summarizers\Sum::make()
                        ->label('Total disetor (lunas)')
                        ->query(fn (\Illuminate\Database\Query\Builder $query) => $query->where('status_pembayaran', 'lunas'))
                        ->formatStateUsing(fn ($state): string => static::rupiah($state))),
                Tables\Columns\TextColumn::make('tanggal_jatuh_tempo')->label('Jatuh Tempo')->date('d/m/Y')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('tanggal_bayar')->label('Tanggal Bayar')->date('d/m/Y')->placeholder('—')->sortable(),
                Tables\Columns\TextColumn::make('status_pembayaran')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (BookingPayment $record): string => $record->status_label)
                    ->color(fn (string $state): string => match ($state) {
                        'lunas' => 'success',
                        'pending_verifikasi', 'kode_diminta' => 'warning',
                        'kode_terbit' => 'info',
                        'ditolak' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('id_registrasi_skpd')->label('ID Registrasi SKPD')->placeholder('—')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('kode_pembayaran')->label('Kode Billing')->placeholder('—')->searchable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status_pembayaran')
                    ->label('Status')
                    ->options([
                        'menunggu_pembayaran' => 'Belum Dibayar',
                        'kode_diminta' => 'Minta Surat Pembayaran',
                        'kode_terbit' => 'Surat Pembayaran Terbit',
                        'pending_verifikasi' => 'Menunggu Verifikasi',
                        'lunas' => 'Lunas',
                        'ditolak' => 'Ditolak / Revisi',
                    ]),
                Tables\Filters\Filter::make('tunggakan')
                    ->label('Tunggakan (lewat jatuh tempo, belum lunas)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('status_pembayaran', '!=', 'lunas')->whereDate('tanggal_jatuh_tempo', '<', now()->toDateString())),
                Tables\Filters\Filter::make('tanggal_bayar')
                    ->label('Tanggal Bayar')
                    ->form([
                        Forms\Components\DatePicker::make('dari')->label('Tanggal bayar dari'),
                        Forms\Components\DatePicker::make('sampai')->label('Sampai'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, string $date) => $q->whereDate('tanggal_bayar', '>=', $date))
                        ->when($data['sampai'] ?? null, fn (Builder $q, string $date) => $q->whereDate('tanggal_bayar', '<=', $date)))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        ($data['dari'] ?? null) ? 'Bayar dari '.Carbon::parse($data['dari'])->format('d/m/Y') : null,
                        ($data['sampai'] ?? null) ? 'Bayar sampai '.Carbon::parse($data['sampai'])->format('d/m/Y') : null,
                    ])),
                Tables\Filters\SelectFilter::make('tahun_jatuh_tempo')
                    ->label('Tahun Jatuh Tempo')
                    ->options(fn (): array => BookingPayment::query()->whereNotNull('tanggal_jatuh_tempo')->get(['tanggal_jatuh_tempo'])->map(fn (BookingPayment $p): int => $p->tanggal_jatuh_tempo->year)->unique()->sortDesc()->mapWithKeys(fn (int $year): array => [(string) $year => (string) $year])->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereYear('tanggal_jatuh_tempo', (int) $data['value']) : $query),
                Tables\Filters\SelectFilter::make('asset_id')
                    ->label('Objek Sewa')
                    ->options(fn (): array => Asset::query()->whereHas('bookings.payments')->orderBy('nama_objek')->pluck('nama_objek', 'id')->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereHas('booking', fn (Builder $b) => $b->where('asset_id', $data['value'])) : $query),
            ])
            ->filtersFormColumns(3)
            ->actions([
                Tables\Actions\Action::make('buka_pengajuan')
                    ->label('Buka')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->iconButton()
                    ->tooltip('Buka tab Pelunasan Uang Sewa pada pengajuan')
                    ->url(fn (BookingPayment $record): string => BookingResource::getUrl('edit', [
                        'record' => $record->booking_id,
                        'activeRelationManager' => array_search(BookingResource\RelationManagers\TerminPaymentsRelationManager::class, BookingResource::getRelations(), true),
                    ])),
            ])
            ->bulkActions([])
            ->emptyStateHeading('Belum ada data setoran untuk filter ini');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLaporanSetoran::route('/'),
        ];
    }
}
