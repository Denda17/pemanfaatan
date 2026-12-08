<?php

namespace App\Services;

use App\Models\AssetPemanfaatan;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Membangun berkas Excel Laporan Sewa dari query yang sudah terfilter.
 * Sel teks selalu ditulis sebagai string agar isian seperti "=1+1" pada nama penyewa tidak dieksekusi sebagai rumus.
 */
class LaporanSewaExporter
{
    /** Teks panjang dibungkus pada lebar tetap supaya lembar tidak melebar ke samping. */
    private const WRAPPED_COLUMN = 'Keterangan';

    private const WRAPPED_COLUMN_WIDTH = 45;

    private const AREA_COLUMNS = ['Luas Tanah (m²)', 'Luas Bangunan (m²)', 'Luas Disewa (m²)'];

    private const MONEY_COLUMNS = ['Tarif Dasar per Tahun (Rp)', 'Bayar per Tahun (Rp)', 'Total Nilai Kontrak (Rp)', 'Estimasi Tarif Saat PKS (Rp)'];

    /**
     * @param  Builder<AssetPemanfaatan>  $query
     * @return array<int, array<string, string|int|float|null>>
     */
    public function rows(Builder $query, bool $withContact = false): array
    {
        return $query
            ->with(['asset', 'booking'])
            ->get()
            ->values()
            ->map(function (AssetPemanfaatan $lease, int $index) use ($withContact): array {
                $row = [
                    'No' => $index + 1,
                    'Objek Sewa' => $lease->asset?->nama_objek,
                    'Kabupaten/Kota' => $lease->asset?->kabupaten_kota,
                    'Jenis Objek' => $lease->asset?->bentuk_objek,
                    'Penyewa' => $lease->nama_mitra,
                    'Jenis Mitra' => $lease->jenis_mitra,
                    'Peruntukan' => $lease->peruntukan,
                    'Mulai' => $lease->tanggal_awal?->format('d/m/Y'),
                    'Berakhir' => $lease->tanggal_akhir?->format('d/m/Y'),
                    'Durasi (Tahun)' => $lease->jangka_waktu_tahun,
                    'Status' => AssetPemanfaatan::REPORT_STATUSES[$lease->status_laporan] ?? $lease->status_laporan,
                    'Nomor PKS' => $lease->nomor_perjanjian,
                    'Nomor Kepgub' => $lease->nomor_kepgub,
                    'Skema Pembayaran' => $lease->mekanisme_pembayaran,
                    'Asal Data' => $lease->asal_data_label,
                ];

                if ($withContact) {
                    $row['Kontak Penyewa'] = $lease->kontak_mitra;
                }

                // Kolom nilai selalu di ujung kanan, sama seperti urutan tabel di panel.
                $row['Keterangan'] = $lease->keterangan;
                $row['Luas Tanah (m²)'] = $this->area($lease->asset?->luas_tanah);
                $row['Luas Bangunan (m²)'] = $this->area($lease->asset?->luas_bangunan);
                $row['Luas Disewa (m²)'] = $this->area($lease->luas_disewa);
                $row['Estimasi Tarif Saat PKS (Rp)'] = $lease->estimasi_tarif_tahunan_saat_pks !== null ? (float) $lease->estimasi_tarif_tahunan_saat_pks : null;
                $row['Tarif Dasar per Tahun (Rp)'] = $lease->besaran_sewa_tahunan !== null ? (float) $lease->besaran_sewa_tahunan : null;
                $row['Bayar per Tahun (Rp)'] = $lease->bayar_per_tahun;
                $row['Total Nilai Kontrak (Rp)'] = $lease->total_sewa !== null ? (float) $lease->total_sewa : null;

                return $row;
            })
            ->all();
    }

    private function area(mixed $value): ?float
    {
        return $value !== null && (float) $value > 0 ? (float) $value : null;
    }

    /**
     * @param  array<int, array<string, string|int|float|null>>  $rows
     */
    public function spreadsheet(array $rows): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Sewa');

        $headers = $rows === [] ? ['Tidak ada data'] : array_keys($rows[0]);

        foreach ($headers as $col => $header) {
            $sheet->setCellValueExplicit([$col + 1, 1], $header, DataType::TYPE_STRING);
            $sheet->getStyle([$col + 1, 1])->getFont()->setBold(true);

            if ($header === self::WRAPPED_COLUMN) {
                $sheet->getColumnDimensionByColumn($col + 1)->setAutoSize(false)->setWidth(self::WRAPPED_COLUMN_WIDTH);

                continue;
            }

            $sheet->getColumnDimensionByColumn($col + 1)->setAutoSize(true);
        }

        foreach ($rows as $rowIndex => $row) {
            foreach (array_values($row) as $col => $value) {
                $header = $headers[$col];
                $cell = [$col + 1, $rowIndex + 2];

                if ($value === null || $value === '') {
                    continue;
                }

                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);

                    if (in_array($header, self::AREA_COLUMNS, true)) {
                        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                    }

                    if (in_array($header, self::MONEY_COLUMNS, true)) {
                        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                    }

                    continue;
                }

                $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);

                if ($header === self::WRAPPED_COLUMN) {
                    $sheet->getStyle($cell)->getAlignment()->setWrapText(true);
                }
            }
        }

        if ($rows !== []) {
            $this->appendTotalRow($sheet, $headers, count($rows));
        }

        // Seluruh sel rata tengah secara vertikal (middle) agar baris dengan teks terbungkus tetap rapi.
        $lastCell = Coordinate::stringFromColumnIndex(count($headers)).max(1, $sheet->getHighestRow());
        $sheet->getStyle("A1:{$lastCell}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        $sheet->freezePane('A2');

        return $spreadsheet;
    }

    /**
     * Baris TOTAL di bawah data: jumlah pembayaran per tahun (skema bertahap) dan total nilai kontrak (rumus SUM agar tetap hidup di Excel).
     *
     * @param  array<int, string>  $headers
     */
    private function appendTotalRow(Worksheet $sheet, array $headers, int $dataRowCount): void
    {
        $totalRow = $dataRowCount + 2;
        $firstRow = 2;
        $lastRow = $dataRowCount + 1;

        // Label tepat di bawah kolom Estimasi Tarif Saat PKS (permintaan pengguna), lalu jumlah di kolom nilai.
        $labelCol = array_search('Estimasi Tarif Saat PKS (Rp)', $headers, true);
        $labelCol = $labelCol === false ? 0 : $labelCol;
        $sheet->setCellValueExplicit([$labelCol + 1, $totalRow], 'TOTAL', DataType::TYPE_STRING);
        $sheet->getStyle([$labelCol + 1, $totalRow])->getFont()->setBold(true);
        $sheet->getStyle([$labelCol + 1, $totalRow])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach (['Bayar per Tahun (Rp)', 'Total Nilai Kontrak (Rp)'] as $header) {
            $col = array_search($header, $headers, true);

            if ($col === false) {
                continue;
            }

            $letter = Coordinate::stringFromColumnIndex($col + 1);
            $cell = [$col + 1, $totalRow];
            $sheet->setCellValue($cell, "=SUM({$letter}{$firstRow}:{$letter}{$lastRow})");
            $sheet->getStyle($cell)->getFont()->setBold(true);
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $sheet->getStyle($cell)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }
    }

    /**
     * Isi berkas .xlsx sebagai string biner.
     *
     * @param  array<int, array<string, string|int|float|null>>  $rows
     */
    public function toXlsx(array $rows): string
    {
        $stream = fopen('php://memory', 'w+');
        (new Xlsx($this->spreadsheet($rows)))->save($stream);
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return $content;
    }
}
