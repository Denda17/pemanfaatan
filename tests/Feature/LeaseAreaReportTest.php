<?php

namespace Tests\Feature;

use App\Filament\Resources\LaporanSewaResource\Pages\ListLaporanSewa;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\User;
use App\Services\LaporanSewaExporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Luas tanah, luas bangunan, dan luas yang disewa pada Laporan Sewa.
 */
class LeaseAreaReportTest extends TestCase
{
    use DatabaseTransactions;

    private function leaseWith(?float $requestedArea, bool $withBooking = true): AssetPemanfaatan
    {
        Notification::fake();

        $asset = Asset::factory()->create([
            'bentuk_objek' => 'Tanah',
            'luas_tanah' => 1200,
            'luas_bangunan' => 300,
        ]);

        $booking = null;

        if ($withBooking) {
            $booking = Booking::createWithUniqueCode([
                'asset_id' => $asset->id,
                'user_id' => User::factory()->create(['role' => 'peminat'])->id,
                'nama_pemohon' => 'Pemohon Luas',
                'email' => 'luas@example.test',
                'nomor_whatsapp' => '081234567890',
                'tipe_pemohon' => 'perorangan',
                'durasi_sewa_tahun' => 1,
                'skema_pembayaran' => 'sekaligus',
                'luas_diminta' => $requestedArea,
                'status' => 'contract_signed',
                'tanggal_booking' => now()->subDays(10),
            ]);
        }

        return AssetPemanfaatan::create([
            'asset_id' => $asset->id,
            'booking_id' => $booking?->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'LSTEST Luas',
            'tanggal_awal' => now()->toDateString(),
            'tanggal_akhir' => now()->addYear()->toDateString(),
            'kategori_status' => 'sewa_aktif',
        ])->fresh(['asset', 'booking']);
    }

    public function test_rented_area_is_the_partial_area_the_whole_object_or_empty_for_legacy_imports(): void
    {
        $this->assertSame(400.0, $this->leaseWith(400)->luas_disewa);
        $this->assertSame(1200.0, $this->leaseWith(null)->luas_disewa);
        $this->assertNull($this->leaseWith(null, withBooking: false)->luas_disewa);
    }

    public function test_export_places_the_area_columns_before_the_value_columns(): void
    {
        $lease = $this->leaseWith(400);

        $row = app(LaporanSewaExporter::class)->rows(AssetPemanfaatan::query()->whereKey($lease->id))[0];
        $keys = array_keys($row);

        $this->assertSame(1200.0, $row['Luas Tanah (m²)']);
        $this->assertSame(300.0, $row['Luas Bangunan (m²)']);
        $this->assertSame(400.0, $row['Luas Disewa (m²)']);
        $this->assertLessThan(array_search('Estimasi Tarif Saat PKS (Rp)', $keys, true), array_search('Luas Disewa (m²)', $keys, true));

        $legacy = $this->leaseWith(null, withBooking: false);
        $legacyRow = app(LaporanSewaExporter::class)->rows(AssetPemanfaatan::query()->whereKey($legacy->id))[0];
        $this->assertNull($legacyRow['Luas Disewa (m²)']);
    }

    public function test_area_columns_are_shown_by_default_in_the_admin_report(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Livewire::actingAs($admin)
            ->test(ListLaporanSewa::class)
            ->assertTableColumnExists('asset.luas_tanah')
            ->assertTableColumnExists('asset.luas_bangunan')
            ->assertTableColumnExists('luas_disewa')
            ->assertTableColumnVisible('luas_disewa');
    }
}
