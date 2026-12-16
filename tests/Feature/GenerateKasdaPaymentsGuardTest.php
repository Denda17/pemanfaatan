<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\AssetPemanfaatanPayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class GenerateKasdaPaymentsGuardTest extends TestCase
{
    use DatabaseTransactions;

    private function importedLease(): AssetPemanfaatan
    {
        return AssetPemanfaatan::create([
            'asset_id' => Asset::factory()->create()->id,
            'jenis_pemanfaatan' => 'Sewa',
            'nama_mitra' => 'Mitra Impor Uji',
            'besaran_sewa_tahunan' => 10000000,
            'jangka_waktu_tahun' => 2,
            'tanggal_awal' => now()->subYears(2)->toDateString(),
            'kategori_status' => 'sewa_aktif',
        ]);
    }

    public function test_command_is_refused_in_production_and_creates_nothing(): void
    {
        $lease = $this->importedLease();
        $this->app['env'] = 'production';

        $this->artisan('bmd:generate-kasda-payments')->assertFailed();

        $this->assertSame(0, AssetPemanfaatanPayment::where('asset_pemanfaatan_id', $lease->id)->count());
    }

    public function test_command_runs_in_production_only_with_the_explicit_flag(): void
    {
        $lease = $this->importedLease();
        $this->app['env'] = 'production';

        $this->artisan('bmd:generate-kasda-payments', ['--force-demo-data' => true])->assertSuccessful();

        $this->assertGreaterThan(0, AssetPemanfaatanPayment::where('asset_pemanfaatan_id', $lease->id)->count());
    }

    public function test_command_runs_normally_outside_production(): void
    {
        $lease = $this->importedLease();

        $this->artisan('bmd:generate-kasda-payments')->assertSuccessful();

        $this->assertGreaterThan(0, AssetPemanfaatanPayment::where('asset_pemanfaatan_id', $lease->id)->count());
    }
}
