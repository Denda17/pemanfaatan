<?php

namespace App\Filament\Resources\LaporanSewaResource\Pages;

use App\Filament\Resources\LaporanSewaResource;
use App\Services\LaporanSewaExporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListLaporanSewa extends ListRecords
{
    protected static string $resource = LaporanSewaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('ekspor_excel')
                ->label('Ekspor Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => LaporanSewaResource::canSeeValues())
                ->modalHeading('Ekspor Laporan Sewa')
                ->modalDescription('Berkas mengikuti filter dan urutan yang sedang aktif.')
                ->form([
                    Forms\Components\Toggle::make('sertakan_kontak')
                        ->label('Sertakan kontak penyewa')
                        ->helperText('Berisi data pribadi (UU PDP). Aktifkan hanya bila diperlukan.')
                        ->default(false),
                ])
                ->action(function (array $data): StreamedResponse {
                    abort_unless(Auth::user()?->canViewLeaseReportValues(), 403);

                    $exporter = app(LaporanSewaExporter::class);
                    $content = $exporter->toXlsx($exporter->rows($this->getFilteredSortedTableQuery(), (bool) ($data['sertakan_kontak'] ?? false)));

                    return response()->streamDownload(function () use ($content): void {
                        echo $content;
                    }, 'laporan-sewa-'.now()->format('Ymd-His').'.xlsx', [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ]);
                }),
        ];
    }
}
