<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ApplicantRestrictionResource\Pages;
use App\Models\ApplicantRestriction;
use App\Models\Asset;
use App\Models\Booking;
use App\Services\ApplicantRestrictionService;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ApplicantRestrictionResource extends Resource
{
    protected static ?string $model = ApplicantRestriction::class;

    protected static ?string $slug = 'daftar-pembatasan-pemohon';

    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';

    protected static ?string $navigationGroup = 'Pelayanan Pemanfaatan';

    protected static ?string $navigationLabel = 'Daftar Pembatasan Pemohon';

    protected static ?string $modelLabel = 'Pembatasan Pemohon';

    protected static ?string $pluralModelLabel = 'Daftar Pembatasan Pemohon';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->isAdmin() && (bool) $user->is_active;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function liftForm(): array
    {
        $required = ApplicantRestriction::LIFT_LETTER_REQUIRED;

        return [
            Forms\Components\TextInput::make('nomor_surat_pencabutan')
                ->label('Nomor Surat Pencabutan')
                ->required($required)
                ->maxLength(255),
            Forms\Components\DatePicker::make('tanggal_surat_pencabutan')
                ->label('Tanggal Surat Pencabutan')
                ->required($required)
                ->maxDate(now()),
            Forms\Components\Textarea::make('alasan_pencabutan')
                ->label('Alasan Pencabutan')
                ->required()
                ->maxLength(1000)
                ->rows(3),
        ];
    }

    /**
     * Jalankan pencabutan dari aksi tabel maupun halaman detail.
     *
     * @param  array<string, mixed>  $data
     */
    public static function runLift(ApplicantRestriction $record, array $data): bool
    {
        try {
            app(ApplicantRestrictionService::class)->lift(
                $record,
                Auth::user(),
                $data['nomor_surat_pencabutan'] ?? null,
                $data['tanggal_surat_pencabutan'] ?? null,
                $data['alasan_pencabutan'] ?? null,
            );
        } catch (\DomainException $e) {
            Notification::make()->title('Pembatasan Tidak Dapat Dicabut')->body($e->getMessage())->danger()->send();

            return false;
        }

        Notification::make()
            ->title('Pembatasan Dicabut')
            ->body('Pemohon dapat mengajukan kembali untuk aset ini.')
            ->success()
            ->send();

        return true;
    }

    public static function canLiftRecord(ApplicantRestriction $record): bool
    {
        return app(ApplicantRestrictionService::class)->canLift($record, Auth::user());
    }

    private const LIFT_DESCRIPTION = 'Pemohon akan dapat mengajukan kembali untuk aset ini. Entri tetap tersimpan sebagai riwayat dan tidak dihapus.';

    public static function liftTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('cabut')
            ->label('Cabut Pembatasan')
            ->icon('heroicon-o-lock-open')
            ->color('success')
            ->visible(fn (ApplicantRestriction $record): bool => static::canLiftRecord($record))
            ->modalHeading('Cabut Pembatasan')
            ->modalDescription(self::LIFT_DESCRIPTION)
            ->modalSubmitActionLabel('Ya, Cabut Pembatasan')
            ->form(static::liftForm())
            ->action(fn (ApplicantRestriction $record, array $data) => static::runLift($record, $data));
    }

    private static function identityLines(ApplicantRestriction $record, bool $masked): string
    {
        $fmt = fn (?string $value): string => $masked ? Booking::maskDigits($value) : (string) $value;

        return collect([
            'NIK' => $record->nik,
            'NIB' => $record->nib,
            'NPWP' => $record->npwp,
            'NIK Penanggung Jawab' => $record->nik_penanggung_jawab,
        ])->filter()->map(fn (string $value, string $label): string => $label.': '.$fmt($value))->implode("\n") ?: '-';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['asset', 'canceller'])
                ->orderByRaw("case when status = 'aktif' then 0 else 1 end")
                ->orderByDesc('cancelled_at'))
            ->columns([
                Tables\Columns\TextColumn::make('nama_pemohon')->label('Nama Pemohon')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('tipe_pemohon')
                    ->label('Tipe')
                    ->formatStateUsing(fn (?string $state): string => $state === 'badan_usaha' ? 'Badan Usaha' : 'Perorangan'),
                Tables\Columns\TextColumn::make('asset.nama_objek')->label('Aset')->wrap(),
                Tables\Columns\TextColumn::make('identitas')
                    ->label('Identitas')
                    ->state(fn (ApplicantRestriction $record): string => static::identityLines($record, true))
                    ->extraAttributes(['style' => 'white-space: pre-line'])
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = Booking::digitsOnly($search);

                        return $digits === null ? $query : $query->orWhere(function (Builder $q) use ($digits): void {
                            foreach (['nik', 'nib', 'npwp', 'nik_penanggung_jawab'] as $column) {
                                $q->orWhere($column, 'like', '%'.$digits.'%');
                            }
                        });
                    }),
                Tables\Columns\TextColumn::make('email')->label('Email')->searchable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('kategori_alasan')
                    ->label('Kategori Alasan')
                    ->badge()
                    ->color(fn (string $state): string => $state === ApplicantRestriction::KATEGORI_BATAL_DEMI_HUKUM ? 'warning' : 'gray')
                    ->formatStateUsing(fn (string $state): string => ApplicantRestriction::KATEGORI_LABELS[$state] ?? $state)
                    ->wrap(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => $state === ApplicantRestriction::STATUS_AKTIF ? 'danger' : 'gray')
                    ->formatStateUsing(fn (string $state): string => ApplicantRestriction::STATUS_LABELS[$state] ?? $state),
                Tables\Columns\TextColumn::make('canceller.name')->label('Dibatalkan Oleh'),
                Tables\Columns\TextColumn::make('cancelled_at')->label('Tanggal Dibatalkan')->dateTime('d M Y H:i'),
                Tables\Columns\TextColumn::make('lifted_at')->label('Tanggal Dicabut')->dateTime('d M Y H:i')->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Status')->options(ApplicantRestriction::STATUS_LABELS),
                Tables\Filters\SelectFilter::make('asset_id')
                    ->label('Aset')
                    ->options(fn (): array => Asset::query()->orderBy('nama_objek')->pluck('nama_objek', 'id')->all())
                    ->searchable(),
                Tables\Filters\SelectFilter::make('kategori_alasan')->label('Kategori Alasan')->options(ApplicantRestriction::KATEGORI_LABELS),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Lihat'),
                static::liftTableAction(),
            ])
            ->emptyStateHeading('Belum ada pemohon yang tercatat')
            ->emptyStateIcon('heroicon-o-shield-exclamation');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Pemohon')->columns(2)->schema([
                Infolists\Components\TextEntry::make('nama_pemohon')->label('Nama Pemohon'),
                Infolists\Components\TextEntry::make('tipe_pemohon')->label('Tipe')
                    ->formatStateUsing(fn (?string $state): string => $state === 'badan_usaha' ? 'Badan Usaha' : 'Perorangan'),
                Infolists\Components\TextEntry::make('nik')->label('NIK')->placeholder('-')->copyable(),
                Infolists\Components\TextEntry::make('nib')->label('NIB')->placeholder('-')->copyable(),
                Infolists\Components\TextEntry::make('npwp')->label('NPWP')->placeholder('-')->copyable(),
                Infolists\Components\TextEntry::make('nik_penanggung_jawab')->label('NIK Penanggung Jawab')->placeholder('-')->copyable(),
                Infolists\Components\TextEntry::make('email')->label('Email')->placeholder('-'),
                Infolists\Components\TextEntry::make('nomor_whatsapp')->label('Nomor WhatsApp')->placeholder('-'),
            ]),
            Infolists\Components\Section::make('Pembatalan')->columns(2)->schema([
                Infolists\Components\TextEntry::make('asset.nama_objek')->label('Aset'),
                Infolists\Components\TextEntry::make('status')->label('Status')->badge()
                    ->color(fn (string $state): string => $state === ApplicantRestriction::STATUS_AKTIF ? 'danger' : 'gray')
                    ->formatStateUsing(fn (string $state): string => ApplicantRestriction::STATUS_LABELS[$state] ?? $state),
                Infolists\Components\TextEntry::make('kategori_alasan')->label('Kategori Alasan')->badge()
                    ->formatStateUsing(fn (string $state): string => ApplicantRestriction::KATEGORI_LABELS[$state] ?? $state),
                Infolists\Components\TextEntry::make('booking.kode_booking')->label('Pengajuan Asal')->placeholder('-')
                    ->url(fn (ApplicantRestriction $record): ?string => $record->booking_id ? BookingResource::getUrl('edit', ['record' => $record->booking_id]) : null),
                Infolists\Components\TextEntry::make('canceller.name')->label('Dibatalkan Oleh')->placeholder('-'),
                Infolists\Components\TextEntry::make('cancelled_at')->label('Tanggal Dibatalkan')->dateTime('d M Y H:i'),
                Infolists\Components\TextEntry::make('catatan')->label('Catatan')->placeholder('-')->columnSpanFull(),
            ]),
            Infolists\Components\Section::make('Pencabutan')
                ->columns(2)
                ->visible(fn (ApplicantRestriction $record): bool => $record->status === ApplicantRestriction::STATUS_DICABUT)
                ->schema([
                    Infolists\Components\TextEntry::make('lifter.name')->label('Dicabut Oleh')->placeholder('-'),
                    Infolists\Components\TextEntry::make('lifted_at')->label('Tanggal Dicabut')->dateTime('d M Y H:i'),
                    Infolists\Components\TextEntry::make('nomor_surat_pencabutan')->label('Nomor Surat')->placeholder('Tanpa nomor surat'),
                    Infolists\Components\TextEntry::make('tanggal_surat_pencabutan')->label('Tanggal Surat')->date('d M Y')->placeholder('-'),
                    Infolists\Components\TextEntry::make('alasan_pencabutan')->label('Alasan Pencabutan')->columnSpanFull(),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListApplicantRestrictions::route('/'),
            'view' => Pages\ViewApplicantRestriction::route('/{record}'),
        ];
    }
}
