<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Berkas Excel Laporan Setoran: lembar 1 ringkasan per penyewa, lembar 2 rincian per setoran.
 * Sel teks selalu ditulis sebagai string agar isian seperti "=1+1" tidak dieksekusi sebagai rumus
 * dan nomor identitas tidak kehilangan angka nol di depan.
 */
class LaporanSetoranExporter
{
    private const MONEY_COLUMNS = [
        'Total Nilai Kontrak (Rp)', 'Total Kewajiban (Rp)', 'Total Disetor (Rp)', 'Sisa Kewajiban (Rp)',
        'Nominal Kewajiban (Rp)', 'Nominal Disetor (Rp)', 'Selisih (Rp)',
    ];

    private const SUM_COLUMNS_SUMMARY = ['Total Kewajiban (Rp)', 'Total Disetor (Rp)', 'Sisa Kewajiban (Rp)'];

    private const SUM_COLUMNS_DETAIL = ['Nominal Kewajiban (Rp)', 'Nominal Disetor (Rp)', 'Selisih (Rp)'];

    /**
     * @param  Builder<BookingPayment>  $query
     * @return Collection<int, BookingPayment>
     */
    private function payments(Builder $query): Collection
    {
        return $query
            ->with(['booking.asset', 'booking.contract', 'booking.assetUnit', 'verifier'])
            ->get();
    }

    /**
     * @return array<string, string|int|float|null>
     */
    private function applicantColumns(Booking $booking, bool $withIdentity, bool $withContact): array
    {
        $columns = [
            'Penyewa' => $booking->nama_pemohon,
            'Jenis Penyewa' => $booking->tipe_pemohon_label,
        ];

        if ($withIdentity) {
            $columns['Nama Instansi'] = $booking->nama_instansi;
            $columns['NIK'] = $booking->nik;
            $columns['NIB'] = $booking->nib;
            $columns['NPWP'] = $booking->npwp;
            $columns['NIK Penanggung Jawab'] = $booking->nik_penanggung_jawab;
        }

        if ($withContact) {
            $columns['Nomor WhatsApp'] = $booking->nomor_whatsapp;
            $columns['Email'] = $booking->email;
        }

        return $columns;
    }

    /**
     * @param  Builder<BookingPayment>  $query
     * @return array{summary: array<int, array<string, string|int|float|null>>, detail: array<int, array<string, string|int|float|null>>}
     */
    public function rows(Builder $query, bool $withIdentity = false, bool $withContact = false): array
    {
        $payments = $this->payments($query);

        $detail = $payments
            ->sortBy([['booking_id', 'asc'], ['termin_ke', 'asc']])
            ->values()
            ->map(function (BookingPayment $payment, int $index) use ($withIdentity, $withContact): array {
                $booking = $payment->booking;
                $lease = $booking?->contract;
                $settled = $payment->status_pembayaran === 'lunas';
                $difference = $settled && $payment->nominal_kewajiban !== null && $payment->nominal_disetor !== null
                    ? (float) $payment->nominal_disetor - (float) $payment->nominal_kewajiban
                    : null;

                return ['No' => $index + 1, 'Kode Booking' => $booking?->kode_booking]
                    + ($booking ? $this->applicantColumns($booking, $withIdentity, $withContact) : [])
                    + [
                        'Objek Sewa' => $booking?->asset?->nama_objek,
                        'Unit' => $booking?->unit_names_text,
                        'Kabupaten/Kota' => $booking?->asset?->kabupaten_kota,
                        'Nomor PKS' => $lease?->nomor_perjanjian,
                        'Nomor Kepgub' => $lease?->nomor_kepgub,
                        'Masa Sewa Mulai' => $lease?->tanggal_awal?->format('d/m/Y'),
                        'Masa Sewa Berakhir' => $lease?->tanggal_akhir?->format('d/m/Y'),
                        'Skema Pembayaran' => $booking?->skema_pembayaran,
                        'Termin' => $payment->termin_ke,
                        'Periode' => $payment->tahun_ke,
                        'Status Setoran' => $payment->status_label,
                        'Jatuh Tempo' => $payment->tanggal_jatuh_tempo?->format('d/m/Y'),
                        'Tanggal Bayar' => $payment->tanggal_bayar?->format('d/m/Y'),
                        'Kode Billing' => $payment->kode_pembayaran,
                        'Nomor Surat Pemberitahuan' => $payment->nomor_surat,
                        'ID Registrasi SKPD' => $payment->id_registrasi_skpd,
                        'Tanggal Penetapan SKPD' => $payment->tanggal_penetapan_skpd?->format('d/m/Y'),
                        'Disahkan Oleh' => $payment->verifier?->name,
                        'Waktu Pengesahan' => $payment->verified_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                        'Nominal Kewajiban (Rp)' => $payment->nominal_kewajiban !== null ? (float) $payment->nominal_kewajiban : null,
                        'Nominal Disetor (Rp)' => $settled && $payment->nominal_disetor !== null ? (float) $payment->nominal_disetor : null,
                        'Selisih (Rp)' => $difference,
                    ];
            })
            ->all();

        $bookingIds = $payments->pluck('booking_id')->unique()->all();
        $allPayments = BookingPayment::query()->whereIn('booking_id', $bookingIds)->get()->groupBy('booking_id');

        $summary = $payments
            ->pluck('booking')
            ->filter()
            ->unique('id')
            ->sortBy('nama_pemohon')
            ->values()
            ->map(function (Booking $booking, int $index) use ($allPayments, $withIdentity, $withContact): array {
                /** @var Collection<int, BookingPayment> $all */
                $all = $allPayments->get($booking->id, collect());
                $lease = $booking->contract;
                $obligation = (float) $all->sum('nominal_kewajiban');
                $deposited = (float) $all->where('status_pembayaran', 'lunas')->sum('nominal_disetor');
                $contractTotal = $lease?->total_sewa ?? $booking->total_nilai_sewa;

                return ['No' => $index + 1, 'Kode Booking' => $booking->kode_booking]
                    + $this->applicantColumns($booking, $withIdentity, $withContact)
                    + [
                        'Objek Sewa' => $booking->asset?->nama_objek,
                        'Unit' => $booking->unit_names_text,
                        'Kabupaten/Kota' => $booking->asset?->kabupaten_kota,
                        'Nomor PKS' => $lease?->nomor_perjanjian,
                        'Masa Sewa Mulai' => $lease?->tanggal_awal?->format('d/m/Y'),
                        'Masa Sewa Berakhir' => $lease?->tanggal_akhir?->format('d/m/Y'),
                        'Skema Pembayaran' => $booking->skema_pembayaran,
                        'Jumlah Termin' => $all->count(),
                        'Termin Lunas' => $all->where('status_pembayaran', 'lunas')->count(),
                        'Total Nilai Kontrak (Rp)' => $contractTotal !== null ? (float) $contractTotal : null,
                        'Total Kewajiban (Rp)' => $obligation,
                        'Total Disetor (Rp)' => $deposited,
                        'Sisa Kewajiban (Rp)' => max(0, $obligation - $deposited),
                    ];
            })
            ->all();

        return ['summary' => $summary, 'detail' => $detail];
    }

    /**
     * @param  array{summary: array<int, array<string, mixed>>, detail: array<int, array<string, mixed>>}  $data
     */
    public function spreadsheet(array $data): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('Ringkasan per Penyewa');
        $this->fillSheet($summarySheet, $data['summary'], self::SUM_COLUMNS_SUMMARY);

        $detailSheet = $spreadsheet->createSheet();
        $detailSheet->setTitle('Rincian Setoran');
        $this->fillSheet($detailSheet, $data['detail'], self::SUM_COLUMNS_DETAIL);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $sumColumns
     */
    private function fillSheet(Worksheet $sheet, array $rows, array $sumColumns): void
    {
        $headers = $rows === [] ? ['Tidak ada data'] : array_keys($rows[0]);

        foreach ($headers as $col => $header) {
            $sheet->setCellValueExplicit([$col + 1, 1], $header, DataType::TYPE_STRING);
            $sheet->getStyle([$col + 1, 1])->getFont()->setBold(true);
            $sheet->getColumnDimensionByColumn($col + 1)->setAutoSize(true);
        }

        foreach ($rows as $rowIndex => $row) {
            foreach (array_values($row) as $col => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $cell = [$col + 1, $rowIndex + 2];

                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);

                    if (in_array($headers[$col], self::MONEY_COLUMNS, true)) {
                        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                    }

                    continue;
                }

                $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
            }
        }

        if ($rows !== []) {
            $this->appendTotalRow($sheet, $headers, count($rows), $sumColumns);
        }

        $lastCell = Coordinate::stringFromColumnIndex(count($headers)).max(1, $sheet->getHighestRow());
        $sheet->getStyle("A1:{$lastCell}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->freezePane('A2');
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string>  $sumColumns
     */
    private function appendTotalRow(Worksheet $sheet, array $headers, int $dataRowCount, array $sumColumns): void
    {
        $totalRow = $dataRowCount + 2;
        $firstSumCol = null;

        foreach ($sumColumns as $header) {
            $col = array_search($header, $headers, true);

            if ($col === false) {
                continue;
            }

            $firstSumCol ??= $col;
            $letter = Coordinate::stringFromColumnIndex($col + 1);
            $cell = [$col + 1, $totalRow];
            $sheet->setCellValue($cell, "=SUM({$letter}2:{$letter}".($dataRowCount + 1).')');
            $sheet->getStyle($cell)->getFont()->setBold(true);
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $sheet->getStyle($cell)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }

        if ($firstSumCol !== null && $firstSumCol > 0) {
            $sheet->setCellValueExplicit([$firstSumCol, $totalRow], 'TOTAL', DataType::TYPE_STRING);
            $sheet->getStyle([$firstSumCol, $totalRow])->getFont()->setBold(true);
            $sheet->getStyle([$firstSumCol, $totalRow])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
    }

    /**
     * Isi berkas .xlsx sebagai string biner.
     *
     * @param  array{summary: array<int, array<string, mixed>>, detail: array<int, array<string, mixed>>}  $data
     */
    public function toXlsx(array $data): string
    {
        $stream = fopen('php://memory', 'w+');
        (new Xlsx($this->spreadsheet($data)))->save($stream);
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return $content;
    }
}
