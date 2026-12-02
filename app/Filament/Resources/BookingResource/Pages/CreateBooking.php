<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateBooking extends CreateRecord
{
    protected static string $resource = BookingResource::class;

    /**
     * Input manual tidak boleh melompati alur: status lanjutan menuntut dokumen/pembayaran terverifikasi.
     */
    protected function beforeCreate(): void
    {
        $status = $this->data['status'] ?? 'pending';

        if (! in_array($status, BookingResource::CREATABLE_STATUSES, true)) {
            Notification::make()
                ->title('Status Awal Tidak Diizinkan')
                ->body('Permohonan baru hanya dapat dibuat dengan status Menunggu atau Verifikasi Berkas. Status lanjutan diubah melalui alur kerja setelah dokumen terverifikasi.')
                ->danger()
                ->send();

            $this->halt();
        }
    }
}
