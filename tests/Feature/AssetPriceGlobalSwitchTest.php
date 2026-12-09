<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetResource\Pages\ListAssets;
use App\Models\AppSetting;
use App\Models\Asset;
use App\Models\AssetUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class AssetPriceGlobalSwitchTest extends TestCase
{
    use DatabaseTransactions;

    private const TARIF = 73456789;

    private const TARIF_UNIT = 41234567;

    private const KOTA = 'Kota Uji Saklar';

    private const REPLACEMENT = 'Tarif ditetapkan setelah penilaian dan negosiasi';

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, true);
    }

    private function asset(bool $showPrice, int $tarif = self::TARIF, bool $multiUnit = false): Asset
    {
        $asset = Asset::factory()->create([
            'estimasi_tarif_tahunan' => $tarif,
            'tampilkan_harga' => $showPrice,
            'is_featured' => true,
            'kabupaten_kota' => self::KOTA,
            'latitude' => -6.9,
            'longitude' => 107.6,
            'tipe_aset' => $multiUnit ? 'kompleks_multi_unit' : 'tunggal',
        ]);

        if ($multiUnit) {
            AssetUnit::create(['asset_id' => $asset->id, 'nomor_unit' => 'A1', 'blok' => 'A', 'kategori_zona' => 'basic', 'kategori_label' => 'Basic', 'tarif_tahunan' => self::TARIF_UNIT, 'status_ketersediaan' => 'tersedia']);
        }

        return $asset;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    /**
     * @return array<int, string>
     */
    private function figures(): array
    {
        return ['73.456.789', '73456789', '41.234.567', '41234567', '55.555.555', '55555555'];
    }

    public function test_global_off_hides_prices_of_assets_whose_own_toggle_is_on(): void
    {
        Asset::query()->update(['is_featured' => false]);
        $asset = $this->asset(true, multiUnit: true);
        AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, false);

        $this->assertFalse($asset->fresh()->showsPriceToPublic());

        $home = $this->get(route('home'))->assertOk();
        $catalog = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk();
        $detail = $this->get(route('catalog.show', $asset->slug))->assertOk()
            ->assertSee(self::REPLACEMENT)
            ->assertDontSee('Simulasi Tarif Sewa BMD')
            ->assertDontSee('Estimasi, dapat dinegosiasi');

        foreach ($this->figures() as $figure) {
            $home->assertDontSee($figure);
            $catalog->assertDontSee($figure);
            $detail->assertDontSee($figure);
        }
    }

    public function test_turning_global_back_on_restores_each_asset_own_choice(): void
    {
        $visible = $this->asset(true);
        $hidden = $this->asset(false, 55555555);

        AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, false);
        $this->assertTrue($visible->fresh()->tampilkan_harga);
        $this->assertFalse($hidden->fresh()->tampilkan_harga);

        AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, true);

        $catalog = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk();
        $catalog->assertSee('73.456.789')->assertDontSee('55.555.555')->assertDontSee('55555555');
        $this->get(route('catalog.show', $hidden->slug))->assertOk()->assertDontSee('55.555.555')->assertSee(self::REPLACEMENT);
    }

    public function test_global_off_removes_price_sort_options_and_ignores_price_sorting(): void
    {
        $this->asset(true);
        $this->assertStringContainsString('tarif_terendah', $this->get(route('catalog.index'))->getContent());

        AppSetting::put(AppSetting::HARGA_TAMPIL_GLOBAL, false);

        $page = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk();
        $page->assertDontSee('tarif_terendah')->assertDontSee('tarif_tertinggi');

        foreach (['tarif_terendah', 'tarif_tertinggi'] as $sort) {
            $sorted = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA, 'sort' => $sort]))->assertOk();
            $sorted->assertDontSee('73.456.789')->assertDontSee('73456789');
        }

        $first = $this->asset(true, 10000000);
        $this->asset(true, 90000000);
        $byDefault = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->viewData('assets')->pluck('id')->all();
        $bySort = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA, 'sort' => 'tarif_terendah']))->viewData('assets')->pluck('id')->all();
        $this->assertSame($byDefault, $bySort, 'urutan tarif jatuh ke urutan terbaru');
        $this->assertContains($first->id, $bySort);
    }

    public function test_admin_changes_the_global_switch_from_the_asset_list_and_it_takes_effect_at_once(): void
    {
        $this->asset(true);
        $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertSee('73.456.789');

        $list = Livewire::actingAs($this->admin())->test(ListAssets::class)
            ->assertDontSee('Harga disembunyikan untuk seluruh aset')
            ->mountAction('tampilan_harga')
            ->assertActionDataSet(['harga_tampil_global' => true])
            ->setActionData(['harga_tampil_global' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertFalse(AppSetting::publicPricesEnabled());
        $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk()->assertDontSee('73.456.789');

        Livewire::actingAs($this->admin())->test(ListAssets::class)
            ->assertSee('Harga disembunyikan untuk seluruh aset (pengaturan global). Pilihan per aset tidak berubah.');
        $this->assertNotNull($list);
    }

    public function test_non_admin_cannot_change_the_global_switch(): void
    {
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        $asset = $this->asset(true);

        Livewire::actingAs($user)->test(ListAssets::class)
            ->assertActionHidden('tampilan_harga')
            ->assertTableBulkActionHidden('sembunyikan_harga')
            ->assertTableBulkActionHidden('tampilkan_harga');

        $this->assertTrue(AppSetting::publicPricesEnabled());
        $this->assertTrue($asset->fresh()->tampilkan_harga);
    }

    public function test_bulk_actions_change_only_the_selected_assets_in_both_directions(): void
    {
        $a = $this->asset(true);
        $b = $this->asset(true);
        $c = $this->asset(true);

        Livewire::actingAs($this->admin())->test(ListAssets::class)
            ->callTableBulkAction('sembunyikan_harga', [$a, $b])
            ->assertHasNoTableBulkActionErrors();

        $this->assertFalse($a->fresh()->tampilkan_harga);
        $this->assertFalse($b->fresh()->tampilkan_harga);
        $this->assertTrue($c->fresh()->tampilkan_harga);

        Livewire::actingAs($this->admin())->test(ListAssets::class)
            ->callTableBulkAction('tampilkan_harga', [$b])
            ->assertHasNoTableBulkActionErrors();

        $this->assertFalse($a->fresh()->tampilkan_harga);
        $this->assertTrue($b->fresh()->tampilkan_harga);
        $this->assertTrue($c->fresh()->tampilkan_harga);
    }
}
