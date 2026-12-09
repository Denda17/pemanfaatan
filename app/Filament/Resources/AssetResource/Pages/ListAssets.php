<?php

namespace App\Filament\Resources\AssetResource\Pages;

use App\Filament\Resources\AssetResource;
use App\Models\AppSetting;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListAssets extends ListRecords
{
    protected static string $resource = AssetResource::class;

    public function getSubheading(): ?string
    {
        return AppSetting::publicPricesEnabled()
            ? null
            : 'Harga disembunyikan untuk seluruh aset (pengaturan global). Pilihan per aset tidak berubah.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('tampilan_harga')
                ->label('Tampilan Harga')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->visible(fn (): bool => AssetResource::canManagePrices())
                ->modalHeading('Tampilan Harga ke Publik')
                ->fillForm(fn (): array => ['harga_tampil_global' => AppSetting::publicPricesEnabled()])
                ->form([
                    Forms\Components\Toggle::make('harga_tampil_global')
                        ->label('Tampilkan harga ke publik (seluruh aset)')
                        ->helperText('Bila OFF, harga semua aset disembunyikan dari beranda, katalog, dan halaman detail tanpa mengubah pilihan per aset. Bila ON, setiap aset kembali mengikuti pilihan masing-masing.'),
                ])
                ->action(function (array $data): void {
                    if (! AssetResource::canManagePrices()) {
                        return;
                    }

                    AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, (bool) $data['harga_tampil_global']);

                    Notification::make()
                        ->title('Pengaturan tampilan harga disimpan')
                        ->body($data['harga_tampil_global'] ? 'Harga ditampilkan sesuai pilihan per aset.' : 'Harga disembunyikan untuk seluruh aset.')
                        ->success()
                        ->send();
                }),

            Actions\CreateAction::make(),
        ];
    }
}
