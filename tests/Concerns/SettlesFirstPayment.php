<?php

namespace Tests\Concerns;

use App\Models\Booking;
use App\Models\BookingPayment;

trait SettlesFirstPayment
{
    /**
     * Catat setoran pertama (Termin 1; pada skema sekaligus ini pelunasan penuh) yang sudah disahkan lunas.
     */
    protected function settleFirstPayment(Booking $booking, string $status = 'lunas'): BookingPayment
    {
        $payment = BookingPayment::firstOrNew(['booking_id' => $booking->id, 'termin_ke' => 1]);
        // Penyiapan data uji boleh menimpa setoran yang sudah lunas.
        $payment->settlementUnlocked = true;

        $payment->fill([
            'tahun_ke' => 'Tahun ke-1',
            'nominal_kewajiban' => $booking->expectedFirstPayment(),
            'nominal_disetor' => $booking->expectedFirstPayment(),
            'kode_pembayaran' => 'BILL-TEST-1',
            'kode_bayar_file_path' => 'booking-termin-billing/surat.pdf',
            'file_path' => 'booking-termin-payments/bukti.pdf',
            'file_name' => 'bukti.pdf',
            'tanggal_bayar' => now(),
            'status_pembayaran' => $status,
        ])->save();

        return $payment;
    }
}
