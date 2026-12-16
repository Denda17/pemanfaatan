<?php

namespace App\Services;

use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingPayment;
use Illuminate\Support\Carbon;

/**
 * Jadwal dan status pembayaran sewa untuk penyewa, tanpa menghitung tanggal jatuh tempo sendiri:
 * tanggal hanya ditampilkan bila petugas sudah mengisinya pada pembayaran.
 *
 * Kontrak impor tidak diberi jadwal: riwayat pembayarannya dapat berisi data hasil generator lama
 * (tanggal dan nomor STS rekaan), jadi dikelola petugas.
 */
class LeasePaymentSchedule
{
    /**
     * @return array{managed_by_officer: bool, rows: array<int, array{label: string, period: string, nominal: float|null, status: string, color: string, due: Carbon|null}>, note: string|null}
     */
    public function for(AssetPemanfaatan $lease): array
    {
        $booking = $lease->booking;

        if (! $booking) {
            return ['managed_by_officer' => true, 'rows' => [], 'note' => null];
        }

        $annual = $lease->besaran_sewa_tahunan !== null ? (float) $lease->besaran_sewa_tahunan : null;
        $total = $lease->total_sewa !== null ? (float) $lease->total_sewa : null;
        $years = max(1, (int) $lease->jangka_waktu_tahun);
        $start = $lease->tanggal_awal?->copy()->startOfDay();

        if ($booking->skema_pembayaran !== 'bertahap') {
            $settled = $booking->isFirstPaymentSettled();

            return ['managed_by_officer' => false, 'note' => null, 'rows' => [[
                'label' => 'Pembayaran sekaligus untuk seluruh masa sewa',
                'period' => $this->period($start, $years),
                'nominal' => $total ?? ($annual !== null ? round($annual * $years, 2) : null),
                'status' => $settled ? 'Lunas' : 'Belum Dibayar',
                'color' => $settled ? 'success' : 'gray',
                'due' => null,
            ]]];
        }

        // Faktor dibekukan saat PKS terbit; tabel yang berlaku hanya dipakai bila snapshot tidak ada.
        $factor = $lease->faktor_penyesuaian !== null
            ? (float) $lease->faktor_penyesuaian
            : Booking::paymentAdjustmentFactor($booking->skema_pembayaran, $years);
        $installment = $annual !== null ? round($annual * $factor, 2) : null;
        $payments = $booking->payments->keyBy('termin_ke');
        $rows = [];

        for ($termin = 1; $termin <= $years; $termin++) {
            /** @var BookingPayment|null $payment */
            $payment = $payments->get($termin);
            $periodStart = $start?->copy()->addYearsNoOverflow($termin - 1);

            $rows[] = [
                'label' => "Termin {$termin} (Tahun ke-{$termin})",
                'period' => $this->period($periodStart, 1),
                'nominal' => $payment?->nominal_kewajiban !== null ? (float) $payment->nominal_kewajiban : $installment,
                'status' => $payment?->status_label ?? 'Belum Dibayar',
                'color' => $payment?->status_color ?? 'gray',
                'due' => $payment?->tanggal_jatuh_tempo,
            ];
        }

        $mismatch = $annual !== null && $total !== null && abs($annual * $years * $factor - $total) > 0.5;

        return [
            'managed_by_officer' => false,
            'factor' => $factor,
            'rows' => $rows,
            'note' => $mismatch ? 'Total kontrak berbeda dari nilai per tahun × durasi × faktor penyesuaian; rincian per termin mengikuti PKS.' : null,
        ];
    }

    private function period(?Carbon $start, int $years): string
    {
        if (! $start) {
            return '—';
        }

        $end = $start->copy()->addYearsNoOverflow($years)->subDay();

        return $start->format('d/m/Y').' – '.$end->format('d/m/Y');
    }
}
