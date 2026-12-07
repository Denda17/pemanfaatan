<?php

namespace App\Filament\Resources\LaporanSewaResource\Pages;

use App\Filament\Resources\LaporanSewaResource;
use App\Services\LaporanSewaExporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListLaporanSewa extends ListRecords
{
    protected static string $resource = LaporanSewaResource::class;

    /**
     * Tabel ini lebar (banyak kolom): font dan jarak dikecilkan khusus halaman ini
     * supaya kolom terakhir tidak terpotong.
     */
    public function mount(): void
    {
        parent::mount();

        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn (): HtmlString => new HtmlString(<<<'HTML'
                <style>
                    .fi-main-ctn, .fi-main, .fi-page, .fi-resource-laporan-sewa, .fi-ta, .fi-ta-ctn { min-width: 0; max-width: 100%; }
                    .fi-resource-laporan-sewa .grid.flex-1 { grid-template-columns: minmax(0, 1fr); }
                    .fi-resource-laporan-sewa .grid.flex-1 > *, .fi-resource-laporan-sewa .grid.flex-1 > * > * { min-width: 0; max-width: 100%; }
                    .fi-resource-laporan-sewa .fi-ta-content { display: block; width: 100%; max-width: 100%; overflow: auto !important; max-height: calc(100vh - 15rem); scrollbar-width: auto; scrollbar-color: #9ca3af #f3f4f6; }
                    .fi-resource-laporan-sewa .fi-ta-content::-webkit-scrollbar { height: 14px; width: 14px; }
                    .fi-resource-laporan-sewa .fi-ta-content::-webkit-scrollbar-track { background: #f3f4f6; }
                    .fi-resource-laporan-sewa .fi-ta-content::-webkit-scrollbar-thumb { background: #9ca3af; border-radius: 7px; border: 3px solid #f3f4f6; }
                    .fi-resource-laporan-sewa .fi-ta-header-cell { padding: .5rem .5rem; position: sticky; top: 0; z-index: 2; background: rgb(249 250 251); }
                    .dark .fi-resource-laporan-sewa .fi-ta-header-cell { background: rgb(31 41 55); }
                    .fi-resource-laporan-sewa .fi-ta-header-cell-label { font-size: .6875rem; line-height: 1rem; white-space: normal; }
                    .fi-resource-laporan-sewa .fi-ta-cell .fi-ta-text,
                    .fi-resource-laporan-sewa .fi-ta-cell > * { padding-left: .5rem; padding-right: .5rem; }
                    .fi-resource-laporan-sewa .fi-ta-cell .fi-ta-text { padding-top: .5rem; padding-bottom: .5rem; }
                    .fi-resource-laporan-sewa .fi-ta-text-item-label,
                    .fi-resource-laporan-sewa .fi-ta-text-summary,
                    .fi-resource-laporan-sewa .fi-ta-summary-row td { font-size: .75rem; line-height: 1.1rem; }
                    .fi-resource-laporan-sewa .fi-ta-text .text-sm { font-size: .6875rem; line-height: 1rem; }
                </style>
                HTML),
            scopes: static::class,
        );
    }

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
