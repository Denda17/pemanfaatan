<?php

namespace App\Services;

use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Menerbitkan kontrak pemanfaatan (AssetPemanfaatan) dari booking yang PKS-nya telah ditandatangani,
 * sehingga penyewa hasil aplikasi ikut tercatat di rekap sewa aktif dan dipantau jatuh tempo.
 */
class ContractIssuanceService
{
    /**
     * Idempoten: satu booking menghasilkan paling banyak satu kontrak.
     * Nilai sewa disalin dari booking (diinput petugas sebelum PKS ditandatangani), bersama salinan estimasi tarif aset.
     */
    public function issueFromBooking(Booking $booking): ?AssetPemanfaatan
    {
        $pks = $booking->pksDocument();

        if (! $pks || blank($pks->nomor_dokumen) || ! $pks->tanggal_dokumen || ! $pks->tanggal_perjanjian) {
            Log::warning('Kontrak tidak diterbitkan: dokumen PKS belum memiliki nomor, tanggal penandatanganan, dan tanggal perjanjian.', [
                'booking' => $booking->kode_booking,
            ]);

            return null;
        }

        return DB::transaction(function () use ($booking, $pks): AssetPemanfaatan {
            $tanggalAwal = $pks->tanggal_perjanjian->copy()->startOfDay();
            $durasi = max(1, (int) $booking->durasi_sewa_tahun);

            $this->syncInstallmentSchedule($booking, $pks->tanggal_perjanjian);

            return AssetPemanfaatan::firstOrCreate(
                ['booking_id' => $booking->id],
                [
                    'asset_id' => $booking->asset_id,
                    'user_id' => $booking->user_id,
                    'jenis_pemanfaatan' => 'Sewa',
                    'nama_mitra' => $booking->isBadanUsaha() ? ($booking->nama_instansi ?: $booking->nama_pemohon) : $booking->nama_pemohon,
                    'jenis_mitra' => $booking->isBadanUsaha() ? 'Swasta / Mitra' : 'Perorangan',
                    'kontak_mitra' => $booking->nomor_whatsapp,
                    'jangka_waktu_tahun' => $durasi,
                    'besaran_sewa_tahunan' => $booking->nilai_sewa_tahunan,
                    'total_sewa' => $booking->total_nilai_sewa ?? $booking->contractTotalValue((float) $booking->nilai_sewa_tahunan),
                    'estimasi_tarif_tahunan_saat_pks' => $booking->estimatedAnnualTariff(),
                    'faktor_penyesuaian' => $booking->paymentFactor(),
                    'mekanisme_pembayaran' => $booking->skema_pembayaran === 'bertahap' ? 'Bertahap' : 'Sekaligus',
                    'nomor_kepgub' => $booking->kepgubDocument()?->nomor_dokumen,
                    'nomor_perjanjian' => $pks->nomor_dokumen,
                    'tanggal_awal' => $tanggalAwal,
                    'tanggal_akhir' => $tanggalAwal->copy()->addYearsNoOverflow($durasi)->subDay(),
                    'status_perpanjangan' => 'aktif',
                    'kategori_status' => 'sewa_aktif',
                    'keterangan' => $this->describeLeasedObject($booking),
                ]
            );
        });
    }

    /**
     * Idempoten: baris termin 2..durasi skema bertahap (status awal terjadwal). Baris yang sudah ada hanya
     * dihitung ulang jatuh temponya bila masih terjadwal (belum ada kode billing); nominal tidak ditimpa.
     */
    public function syncInstallmentSchedule(Booking $booking, Carbon $tanggalPerjanjian): void
    {
        $durasi = max(1, (int) $booking->durasi_sewa_tahun);

        if ($booking->skema_pembayaran !== 'bertahap' || $durasi < 2) {
            return;
        }

        $nominal = $booking->nilai_sewa_tahunan !== null
            ? round((float) $booking->nilai_sewa_tahunan * Booking::paymentAdjustmentFactor($booking->skema_pembayaran, $durasi), 2)
            : null;

        for ($termin = 2; $termin <= $durasi; $termin++) {
            $due = BookingPayment::dueDateForTermin($tanggalPerjanjian, $termin);

            $payment = BookingPayment::firstOrCreate(
                ['booking_id' => $booking->id, 'termin_ke' => $termin],
                [
                    'tahun_ke' => 'Tahun ke-'.$termin,
                    'nominal_kewajiban' => $nominal,
                    'tanggal_jatuh_tempo' => $due,
                    'status_pembayaran' => BookingPayment::STATUS_SCHEDULED,
                ]
            );

            if (! $payment->wasRecentlyCreated && $payment->isScheduled() && ! $payment->tanggal_jatuh_tempo?->isSameDay($due)) {
                $payment->update(['tanggal_jatuh_tempo' => $due]);
            }
        }
    }

    private function describeLeasedObject(Booking $booking): string
    {
        $parts = ["Kontrak diterbitkan otomatis dari booking {$booking->kode_booking}."];

        if ($booking->luas_diminta) {
            $luas = rtrim(rtrim(number_format((float) $booking->luas_diminta, 2, ',', '.'), '0'), ',');
            $parts[] = "Sewa sebagian: {$luas} m²".($booking->keterangan_lokasi_sebagian ? " ({$booking->keterangan_lokasi_sebagian})" : '').'.';
        }

        if ($booking->selected_units->isNotEmpty()) {
            $parts[] = 'Unit: '.$booking->unit_names_text.'.';
        }

        return implode(' ', $parts);
    }
}
