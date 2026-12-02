<?php

namespace App\Filament\Resources\BookingResource\RelationManagers;

use App\Models\Booking;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class StatusHistoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'statusHistories';

    protected static ?string $title = 'Riwayat Perubahan Status';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $label = fn (?string $status): string => $status
            ? (new Booking(['status' => $status]))->status_label
            : '-';

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d/m/Y H:i'),
                Tables\Columns\TextColumn::make('from_status')
                    ->label('Dari')
                    ->formatStateUsing($label),
                Tables\Columns\TextColumn::make('to_status')
                    ->label('Menjadi')
                    ->formatStateUsing($label),
                Tables\Columns\TextColumn::make('source')
                    ->label('Oleh')
                    ->formatStateUsing(fn ($state, $record) => $record->user?->name ?? ucfirst((string) $state))
                    ->description(fn ($record) => ucfirst($record->source)),
                Tables\Columns\TextColumn::make('reason')
                    ->label('Alasan')
                    ->wrap()
                    ->placeholder('-'),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([10, 25]);
    }
}
