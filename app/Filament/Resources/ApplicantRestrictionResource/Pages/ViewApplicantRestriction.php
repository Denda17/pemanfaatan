<?php

namespace App\Filament\Resources\ApplicantRestrictionResource\Pages;

use App\Filament\Resources\ApplicantRestrictionResource;
use App\Models\ApplicantRestriction;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewApplicantRestriction extends ViewRecord
{
    protected static string $resource = ApplicantRestrictionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('cabut')
                ->label('Cabut Pembatasan')
                ->icon('heroicon-o-lock-open')
                ->color('success')
                ->visible(fn (ApplicantRestriction $record): bool => ApplicantRestrictionResource::canLiftRecord($record))
                ->modalHeading('Cabut Pembatasan')
                ->modalDescription('Pemohon akan dapat mengajukan kembali untuk aset ini. Entri tetap tersimpan sebagai riwayat dan tidak dihapus.')
                ->modalSubmitActionLabel('Ya, Cabut Pembatasan')
                ->form(ApplicantRestrictionResource::liftForm())
                ->action(function (ApplicantRestriction $record, array $data): void {
                    if (ApplicantRestrictionResource::runLift($record, $data)) {
                        $this->record->refresh();
                    }
                }),
        ];
    }
}
