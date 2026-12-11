<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\ApplicantRestriction;
use App\Models\Booking;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Arr;

class CreateBooking extends CreateRecord
{
    protected static string $resource = BookingResource::class;

    /**
     * Input manual tidak boleh melompati alur: status lanjutan menuntut dokumen/pembayaran terverifikasi.
     */
    protected function beforeCreate(): void
    {
        $restriction = ApplicantRestriction::blocking(
            (int) ($this->data['asset_id'] ?? 0),
            Arr::only($this->data, array_keys(Booking::IDENTITY_FIELDS)),
        );

        if ($restriction) {
            Notification::make()
                ->title('Pemohon Tercatat pada Daftar Pembatasan')
                ->body(ApplicantRestriction::ADMIN_BLOCK_MESSAGE)
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }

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
