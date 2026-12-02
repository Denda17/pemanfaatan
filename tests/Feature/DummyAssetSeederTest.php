<?php

namespace Tests\Feature;

use App\Models\Asset;
use Database\Seeders\DummyAssetSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DummyAssetSeederTest extends TestCase
{
    use DatabaseTransactions;

    public function test_seeds_three_single_and_two_multi_unit_assets_ready_to_rent(): void
    {
        $this->seed(DummyAssetSeeder::class);

        $assets = Asset::where('kode_aset', 'like', 'DUMMY-%')->get();

        $this->assertCount(5, $assets);
        $this->assertCount(3, $assets->where('tipe_aset', 'tunggal'));
        $this->assertCount(2, $assets->where('tipe_aset', 'kompleks_multi_unit'));
        $this->assertTrue($assets->every(fn (Asset $a) => $a->status_ketersediaan === 'tersedia'));

        foreach ($assets->where('tipe_aset', 'kompleks_multi_unit') as $multi) {
            $this->assertTrue($multi->isMultiUnit());
            $this->assertGreaterThanOrEqual(6, $multi->units()->count());
            $this->assertSame(0, $multi->units()->where('status_ketersediaan', '!=', 'tersedia')->count());
        }

        $this->assertSame(1, $assets->where('terima_sewa_sebagian', true)->count());
    }

    public function test_is_idempotent_and_keeps_existing_availability_status(): void
    {
        $this->seed(DummyAssetSeeder::class);

        $asset = Asset::where('kode_aset', 'DUMMY-002')->firstOrFail();
        $asset->update(['status_ketersediaan' => 'proses_booking']);
        $unit = Asset::where('kode_aset', 'DUMMY-004')->firstOrFail()->units()->firstOrFail();
        $unit->update(['status_ketersediaan' => 'proses_booking']);

        $this->seed(DummyAssetSeeder::class);

        $this->assertSame(5, Asset::where('kode_aset', 'like', 'DUMMY-%')->count());
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);
        $this->assertSame('proses_booking', $unit->fresh()->status_ketersediaan);
        $this->assertSame(6, Asset::where('kode_aset', 'DUMMY-004')->firstOrFail()->units()->count());
    }

    public function test_dummy_assets_appear_in_the_ready_to_rent_catalog(): void
    {
        $this->seed(DummyAssetSeeder::class);

        $this->get(route('catalog.siap-sewa'))
            ->assertOk()
            ->assertSee('Lahan Strategis Jl. Soekarno-Hatta')
            ->assertSee('Kompleks Ruko Harapan Indah');
    }
}
