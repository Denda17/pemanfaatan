<?php

namespace App\Filament\Resources\LaporanSetoranResource\Pages;

use App\Filament\Resources\LaporanSetoranResource;
use App\Models\AuditLog;
use App\Services\LaporanSetoranExporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListLaporanSetoran extends ListRecords
{
    protected static string $resource = LaporanSetoranResource::class;

    /**
     * Tabel lebar (banyak kolom): font dan jarak dikecilkan khusus halaman ini agar proporsional
     * dan kolom terakhir tidak terpotong.
     */
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn (): HtmlString => new HtmlString(<<<'HTML'
                <style>
                    .fi-main-ctn, .fi-main, .fi-page, .fi-resource-laporan-setoran, .fi-ta, .fi-ta-ctn { min-width: 0; max-width: 100%; }
                    .fi-resource-laporan-setoran .grid.flex-1 { grid-template-columns: minmax(0, 1fr); }
                    .fi-resource-laporan-setoran .grid.flex-1 > *, .fi-resource-laporan-setoran .grid.flex-1 > * > * { min-width: 0; max-width: 100%; }
                    .fi-resource-laporan-setoran .fi-ta-content { display: block; width: 100%; max-width: 100%; overflow: auto !important; max-height: calc(100vh - 15rem); scrollbar-width: auto; scrollbar-color: #9ca3af #f3f4f6; }
                    .fi-resource-laporan-setoran .fi-ta-content::-webkit-scrollbar { height: 14px; width: 14px; }
                    .fi-resource-laporan-setoran .fi-ta-content::-webkit-scrollbar-track { background: #f3f4f6; }
                    .fi-resource-laporan-setoran .fi-ta-content::-webkit-scrollbar-thumb { background: #9ca3af; border-radius: 7px; border: 3px solid #f3f4f6; }
                    .fi-resource-laporan-setoran .fi-ta-header-cell { padding: .375rem .5rem; position: sticky; top: 0; z-index: 2; background: rgb(249 250 251); }
                    .dark .fi-resource-laporan-setoran .fi-ta-header-cell { background: rgb(31 41 55); }
                    .fi-resource-laporan-setoran .fi-ta-header-cell-label { font-size: .625rem; line-height: .9rem; white-space: normal; }
                    .fi-resource-laporan-setoran .fi-ta-cell .fi-ta-text,
                    .fi-resource-laporan-setoran .fi-ta-cell > * { padding-left: .5rem; padding-right: .5rem; }
                    .fi-resource-laporan-setoran .fi-ta-cell .fi-ta-text { padding-top: .375rem; padding-bottom: .375rem; }
                    .fi-resource-laporan-setoran .fi-ta-text-item-label,
                    .fi-resource-laporan-setoran .fi-ta-text-summary,
                    .fi-resource-laporan-setoran .fi-ta-summary-row td { font-size: .6875rem; line-height: 1rem; }
                    .fi-resource-laporan-setoran .fi-ta-text .text-sm,
                    .fi-resource-laporan-setoran .fi-ta-text-item-description { font-size: .625rem; line-height: .9rem; }
                    .fi-resource-laporan-setoran .fi-badge { font-size: .625rem; padding: .125rem .375rem; }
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
                ->visible(fn (): bool => (bool) Auth::user()?->canViewLeaseReportValues())
                ->modalHeading('Ekspor Laporan Setoran')
                ->modalDescription('Berkas berisi dua lembar (ringkasan per penyewa dan rincian setoran) dan mengikuti filter yang sedang aktif.')
                ->form([
                    Forms\Components\Toggle::make('sertakan_identitas')
                        ->label('Sertakan identitas penyewa (NIK, NIB, NPWP)')
                        ->helperText('Berisi data pribadi (UU PDP). Aktifkan hanya bila diperlukan.')
                        ->default(false),
                    Forms\Components\Toggle::make('sertakan_kontak')
                        ->label('Sertakan kontak penyewa (WhatsApp, email)')
                        ->helperText('Berisi data pribadi (UU PDP). Aktifkan hanya bila diperlukan.')
                        ->default(false),
                ])
                ->action(function (array $data): StreamedResponse {
                    abort_unless(Auth::user()?->canViewLeaseReportValues(), 403);

                    $withIdentity = (bool) ($data['sertakan_identitas'] ?? false);
                    $withContact = (bool) ($data['sertakan_kontak'] ?? false);

                    $exporter = app(LaporanSetoranExporter::class);
                    $rows = $exporter->rows($this->getFilteredSortedTableQuery(), $withIdentity, $withContact);

                    AuditLog::create([
                        'user_id' => Auth::id(),
                        'auditable_type' => 'laporan_setoran',
                        'auditable_id' => 0,
                        'action' => 'ekspor_laporan_setoran',
                        'new_values' => [
                            'jumlah_setoran' => count($rows['detail']),
                            'jumlah_penyewa' => count($rows['summary']),
                            'sertakan_identitas' => $withIdentity,
                            'sertakan_kontak' => $withContact,
                            'filter' => $this->tableFilters,
                        ],
                    ]);

                    $content = $exporter->toXlsx($rows);

                    return response()->streamDownload(function () use ($content): void {
                        echo $content;
                    }, 'laporan-setoran-'.now()->format('Ymd-His').'.xlsx', [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ]);
                }),
        ];
    }
}
