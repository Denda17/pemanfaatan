<?php

namespace Tests\Feature;

use App\Filament\Resources\LaporanSewaResource\Pages\ListLaporanSewa;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\User;
use App\Services\LaporanSewaExporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class LaporanSewaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(bool $kepala = false): User
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        if ($kepala) {
            $admin->makeKepalaUptd();
        }

        return $admin->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function lease(array $overrides = []): AssetPemanfaatan
    {
        return AssetPemanfaatan::create(array_merge([
            'asset_id' => Asset::factory()->create(['kabupaten_kota' => 'Kota Uji', 'bentuk_objek' => 'Gedung'])->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'LSTEST Mitra',
            'jenis_mitra' => 'Swasta / Mitra',
            'kontak_mitra' => '081200000001',
            'besaran_sewa_tahunan' => 50000000,
            'total_sewa' => 100000000,
            'jangka_waktu_tahun' => 2,
            'mekanisme_pembayaran' => 'Sekaligus',
            'tanggal_awal' => '2026-01-01',
            'tanggal_akhir' => '2027-12-31',
            'kategori_status' => 'sewa_aktif',
            'status_perpanjangan' => 'aktif',
        ], $overrides));
    }

    private function page(User $user): Testable
    {
        // DB test berisi data legacy; tampilkan semua baris agar asersi tidak terpotong paginasi.
        return Livewire::actingAs($user)->test(ListLaporanSewa::class)->set('tableRecordsPerPage', 'all');
    }

    public function test_report_status_filter_and_display_always_agree(): void
    {
        $fixtures = [
            'legacy sewa aktif yang sudah lewat' => $this->lease(['tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']),
            'berakhir kemarin' => $this->lease(['tanggal_akhir' => '2026-12-06']),
            'berakhir hari ini = masih berjalan' => $this->lease(['tanggal_akhir' => '2026-12-07']),
            'tepat batas peringatan' => $this->lease(['tanggal_akhir' => '2027-06-07']),
            'sehari setelah batas peringatan' => $this->lease(['tanggal_akhir' => '2027-06-08']),
            'aktif panjang' => $this->lease(['tanggal_akhir' => '2029-01-01']),
            'aktif tanpa tanggal akhir' => $this->lease(['tanggal_akhir' => null]),
            'kategori dalam proses' => $this->lease(['kategori_status' => 'dalam_proses', 'tanggal_awal' => null, 'tanggal_akhir' => null]),
            'kategori berakhir bertanggal masa depan' => $this->lease(['kategori_status' => 'berakhir', 'tanggal_akhir' => '2030-01-01']),
            'kategori kosong' => $this->lease(['kategori_status' => null, 'tanggal_akhir' => '2027-01-15']),
        ];
        $ids = collect($fixtures)->map->id->all();

        $expected = [
            'berakhir' => ['legacy sewa aktif yang sudah lewat', 'berakhir kemarin', 'kategori berakhir bertanggal masa depan'],
            'akan_berakhir' => ['berakhir hari ini = masih berjalan', 'tepat batas peringatan', 'kategori kosong'],
            'aktif' => ['sehari setelah batas peringatan', 'aktif panjang', 'aktif tanpa tanggal akhir'],
            'dalam_proses' => ['kategori dalam proses'],
        ];

        foreach ($expected as $status => $names) {
            $viaScope = AssetPemanfaatan::query()->whereIn('id', $ids)->statusLaporan($status)->pluck('id')->sort()->values()->all();
            $viaAccessor = collect($fixtures)->filter(fn (AssetPemanfaatan $l) => $l->fresh()->status_laporan === $status)->map->id->sort()->values()->all();
            $named = collect($names)->map(fn (string $name) => $fixtures[$name]->id)->sort()->values()->all();

            $this->assertSame($named, $viaScope, "scope {$status}");
            $this->assertSame($named, $viaAccessor, "accessor {$status}");
        }
    }

    public function test_year_scope_covers_contracts_overlapping_the_year(): void
    {
        $long = $this->lease(['tanggal_awal' => '2024-06-01', 'tanggal_akhir' => '2027-05-31']);
        $endedPrev = $this->lease(['tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);
        $startsLater = $this->lease(['tanggal_awal' => '2027-01-01', 'tanggal_akhir' => '2028-12-31']);
        $undated = $this->lease(['tanggal_awal' => null, 'tanggal_akhir' => null]);
        $ids = [$long->id, $endedPrev->id, $startsLater->id, $undated->id];

        $inYear = fn (int $year): array => AssetPemanfaatan::query()->whereIn('id', $ids)->aktifPadaTahun($year)->pluck('id')->sort()->values()->all();

        $this->assertSame([$long->id, $endedPrev->id], collect($inYear(2024))->sort()->values()->all());
        $this->assertSame([$long->id], $inYear(2026));
        $this->assertSame([$long->id, $startsLater->id], collect($inYear(2027))->sort()->values()->all());
        $this->assertSame([$startsLater->id], $inYear(2028));
    }

    public function test_year_filter_hides_other_years_and_can_include_undated_contracts(): void
    {
        $current = $this->lease(['nama_mitra' => 'LSTEST Sekarang']);
        $old = $this->lease(['nama_mitra' => 'LSTEST Lama', 'tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);
        $undated = $this->lease(['nama_mitra' => 'LSTEST Tanpa Tanggal', 'kategori_status' => 'dalam_proses', 'tanggal_awal' => null, 'tanggal_akhir' => null]);

        $page = $this->page($this->admin());

        $page->filterTable('periode', ['tahun' => '2026', 'sertakan_tanpa_tanggal' => false])
            ->assertCanSeeTableRecords([$current])
            ->assertCanNotSeeTableRecords([$old, $undated]);

        $page->filterTable('periode', ['tahun' => '2026', 'sertakan_tanpa_tanggal' => true])
            ->assertCanSeeTableRecords([$current, $undated])
            ->assertCanNotSeeTableRecords([$old]);

        $page->filterTable('periode', ['tahun' => '2024', 'sertakan_tanpa_tanggal' => false])
            ->assertCanSeeTableRecords([$old])
            ->assertCanNotSeeTableRecords([$current]);
    }

    public function test_status_region_type_and_origin_filters(): void
    {
        $ended = $this->lease(['nama_mitra' => 'LSTEST Selesai', 'tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);
        $running = $this->lease(['nama_mitra' => 'LSTEST Jalan']);
        $otherRegion = $this->lease(['nama_mitra' => 'LSTEST Daerah Lain', 'asset_id' => Asset::factory()->create(['kabupaten_kota' => 'Kota Lain', 'bentuk_objek' => 'Tanah'])->id]);

        $page = $this->page($this->admin())->removeTableFilter('periode');

        $page->filterTable('status_laporan', 'berakhir')->assertCanSeeTableRecords([$ended])->assertCanNotSeeTableRecords([$running]);
        $page->resetTableFilters()->removeTableFilter('periode');

        $page->filterTable('kabupaten_kota', 'Kota Lain')->assertCanSeeTableRecords([$otherRegion])->assertCanNotSeeTableRecords([$running, $ended]);
        $page->resetTableFilters()->removeTableFilter('periode');

        $page->filterTable('bentuk_objek', 'Tanah')->assertCanSeeTableRecords([$otherRegion])->assertCanNotSeeTableRecords([$running]);
        $page->resetTableFilters()->removeTableFilter('periode');

        $page->filterTable('asal_data', 'aplikasi')->assertCanNotSeeTableRecords([$running, $ended]);
    }

    public function test_search_is_case_insensitive_and_reaches_the_booking_purpose(): void
    {
        $byName = $this->lease(['nama_mitra' => 'LSTEST Alpha Sejahtera']);
        $owner = User::factory()->create(['role' => 'peminat']);
        $booking = Booking::create([
            'asset_id' => Asset::factory()->create()->id,
            'user_id' => $owner->id,
            'nama_pemohon' => 'Pemohon',
            'email' => $owner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'rencana_peruntukan' => 'Galeri Seni Rupa Khusus',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'approved',
            'tanggal_booking' => now(),
        ]);
        $byPurpose = $this->lease(['nama_mitra' => 'LSTEST Beta', 'booking_id' => $booking->id, 'user_id' => $owner->id]);
        $other = $this->lease(['nama_mitra' => 'LSTEST Gamma']);

        $page = $this->page($this->admin())->removeTableFilter('periode');

        $page->searchTable('lstest alpha')->assertCanSeeTableRecords([$byName])->assertCanNotSeeTableRecords([$other, $byPurpose]);
        $page->searchTable('seni rupa khusus')->assertCanSeeTableRecords([$byPurpose])->assertCanNotSeeTableRecords([$byName, $other]);
    }

    public function test_values_and_contacts_are_available_to_every_active_admin(): void
    {
        $lease = $this->lease();

        foreach ([$this->admin(), $this->admin(kepala: true)] as $user) {
            $this->page($user)->removeTableFilter('periode')
                ->assertSuccessful()
                ->assertCanSeeTableRecords([$lease])
                ->assertTableColumnVisible('besaran_sewa_tahunan')
                ->assertTableColumnVisible('total_sewa')
                ->assertTableColumnVisible('kontak_mitra');
        }
    }

    public function test_summary_row_renders_with_leases_that_have_no_value(): void
    {
        $this->lease(['besaran_sewa_tahunan' => null, 'total_sewa' => null]);
        $this->lease(['besaran_sewa_tahunan' => 25000000, 'total_sewa' => 50000000]);

        $this->page($this->admin(kepala: true))->removeTableFilter('periode')->assertSuccessful();
    }

    public function test_every_active_admin_can_export_and_download_a_file(): void
    {
        $this->lease();

        foreach ([$this->admin(), $this->admin(kepala: true)] as $user) {
            $this->page($user)
                ->assertActionVisible('ekspor_excel')
                ->callAction('ekspor_excel', data: ['sertakan_kontak' => false])
                ->assertFileDownloaded();
        }
    }

    public function test_exporter_follows_the_filtered_query_and_adds_contacts_only_on_request(): void
    {
        $in = $this->lease(['nama_mitra' => 'LSTEST Masuk']);
        $out = $this->lease(['nama_mitra' => 'LSTEST Keluar', 'tanggal_awal' => '2023-01-01', 'tanggal_akhir' => '2024-12-31']);
        $query = fn () => AssetPemanfaatan::query()->whereIn('id', [$in->id, $out->id])->aktifPadaTahun(2026);

        $withoutContact = app(LaporanSewaExporter::class)->rows($query());
        $this->assertCount(1, $withoutContact);
        $this->assertSame('LSTEST Masuk', $withoutContact[0]['Penyewa']);
        $this->assertArrayNotHasKey('Kontak Penyewa', $withoutContact[0]);
        $this->assertSame(50000000.0, $withoutContact[0]['Tarif Dasar per Tahun (Rp)']);
        $this->assertSame('Aktif', $withoutContact[0]['Status']);
        $this->assertSame('Impor Excel', $withoutContact[0]['Asal Data']);

        $withContact = app(LaporanSewaExporter::class)->rows($query(), withContact: true);
        $this->assertSame('081200000001', $withContact[0]['Kontak Penyewa']);

        foreach ([$withoutContact, $withContact] as $rows) {
            $this->assertSame(
                ['Tarif Dasar per Tahun (Rp)', 'Bayar per Tahun (Rp)', 'Total Nilai Kontrak (Rp)'],
                array_slice(array_keys($rows[0]), -3),
            );
        }
    }

    public function test_export_ends_with_a_total_row_summing_payment_per_year_and_contract_total(): void
    {
        $installment = $this->installmentLease(100000000, 3);
        $lumpSum = $this->lease(['nama_mitra' => 'LSTEST Sekaligus', 'besaran_sewa_tahunan' => 30000000, 'total_sewa' => 90000000]);
        $exporter = app(LaporanSewaExporter::class);

        $xlsx = $exporter->toXlsx($exporter->rows(AssetPemanfaatan::query()->whereIn('id', [$installment->id, $lumpSum->id])->orderBy('id')));

        $path = tempnam(sys_get_temp_dir(), 'lap').'.xlsx';
        file_put_contents($path, $xlsx);
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $table = $sheet->toArray();
        $headers = array_flip(array_filter($table[0]));

        $this->assertCount(4, $table);
        $this->assertSame('TOTAL', $table[3][$headers['Estimasi Tarif Saat PKS (Rp)']]);
        // Hanya kontrak bertahap yang punya pembayaran per tahun (100 jt × 125%); sekaligus dikosongkan.
        $this->assertEquals(125000000, $sheet->getCell([$headers['Bayar per Tahun (Rp)'] + 1, 4])->getCalculatedValue());
        $this->assertEquals(465000000, $sheet->getCell([$headers['Total Nilai Kontrak (Rp)'] + 1, 4])->getCalculatedValue());
        $this->assertNull($table[3][$headers['Tarif Dasar per Tahun (Rp)']]);
    }

    private function installmentLease(float $annualRate, int $years): AssetPemanfaatan
    {
        $lease = $this->lease([
            'nama_mitra' => 'LSTEST Bertahap',
            'besaran_sewa_tahunan' => $annualRate,
            'total_sewa' => $annualRate * $years * Booking::paymentAdjustmentFactor('bertahap', $years),
        ]);

        $booking = Booking::createWithUniqueCode([
            'asset_id' => $lease->asset_id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Bertahap',
            'email' => 'bertahap@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => $years,
            'skema_pembayaran' => 'bertahap',
            'status' => 'contract_signed',
            'tanggal_booking' => now()->subDays(10),
        ]);
        $lease->update(['booking_id' => $booking->id]);

        return $lease->fresh(['asset', 'booking']);
    }

    public function test_pay_per_year_shows_the_adjusted_installment_only_for_installment_contracts(): void
    {
        $installment = $this->installmentLease(100000000, 3);
        $lumpSum = $this->lease(['nama_mitra' => 'LSTEST Sekaligus']);

        $this->assertSame(125000000.0, $installment->bayar_per_tahun);
        $this->assertNull($lumpSum->bayar_per_tahun);

        $this->page($this->admin())->removeTableFilter('periode')->assertSuccessful()
            ->assertTableColumnVisible('bayar_per_tahun');
    }

    public function test_long_remarks_are_wrapped_in_a_fixed_width_column(): void
    {
        $lease = $this->lease(['keterangan' => str_repeat('Catatan panjang tentang kontrak sewa ini. ', 20)]);
        $exporter = app(LaporanSewaExporter::class);

        $xlsx = $exporter->toXlsx($exporter->rows(AssetPemanfaatan::query()->whereKey($lease->id)));

        $path = tempnam(sys_get_temp_dir(), 'lap').'.xlsx';
        file_put_contents($path, $xlsx);
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $col = array_flip(array_filter($sheet->toArray()[0]))['Keterangan'] + 1;

        $this->assertTrue($sheet->getCell([$col, 2])->getStyle()->getAlignment()->getWrapText());
        $this->assertFalse($sheet->getColumnDimensionByColumn($col)->getAutoSize());
        $this->assertSame('center', $sheet->getCell([$col, 2])->getStyle()->getAlignment()->getVertical());
        $this->assertSame('center', $sheet->getCell([1, 2])->getStyle()->getAlignment()->getVertical());
        $this->assertSame('center', $sheet->getCell([$col, 1])->getStyle()->getAlignment()->getVertical());
        $this->assertEquals(45, $sheet->getColumnDimensionByColumn($col)->getWidth());
    }

    public function test_exported_text_is_never_treated_as_a_formula(): void
    {
        $lease = $this->lease(['nama_mitra' => '=HYPERLINK("http://contoh.test","klik")']);
        $exporter = app(LaporanSewaExporter::class);

        $xlsx = $exporter->toXlsx($exporter->rows(AssetPemanfaatan::query()->whereKey($lease->id)));

        $path = tempnam(sys_get_temp_dir(), 'lap').'.xlsx';
        file_put_contents($path, $xlsx);
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $headers = array_flip(array_filter($sheet->toArray()[0]));
        $cell = $sheet->getCell([$headers['Penyewa'] + 1, 2]);

        $this->assertSame('s', $cell->getDataType());
        $this->assertSame('=HYPERLINK("http://contoh.test","klik")', $cell->getValue());
    }

    public function test_only_active_admins_may_view_lease_report_values(): void
    {
        $this->assertTrue($this->admin()->canViewLeaseReportValues());
        $this->assertTrue($this->admin(kepala: true)->canViewLeaseReportValues());
        $this->assertFalse(User::factory()->create(['role' => 'admin', 'is_active' => false])->canViewLeaseReportValues());
        $this->assertFalse(User::factory()->create(['role' => 'peminat'])->canViewLeaseReportValues());
    }
}
