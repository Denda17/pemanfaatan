<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Models\Asset;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class AssetPriceVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private const TARIF = 73456789;

    private const TARIF_UNIT = 41234567;

    private const KOTA = 'Kota Uji Harga';

    private const REPLACEMENT = 'Tarif ditetapkan setelah penilaian dan negosiasi';

    private function asset(bool $showPrice, bool $multiUnit = false): Asset
    {
        Asset::query()->update(['is_featured' => false]);

        $asset = Asset::factory()->create([
            'estimasi_tarif_tahunan' => self::TARIF,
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

    /**
     * @return array<int, string>
     */
    private function forbiddenFigures(): array
    {
        return ['73.456.789', '73456789', '41.234.567', '41234567'];
    }

    public function test_price_is_shown_by_default_on_home_catalog_and_detail(): void
    {
        $asset = $this->asset(true, multiUnit: true);

        $this->assertTrue($asset->fresh()->tampilkan_harga);

        $this->get(route('home'))->assertOk()->assertSee('Rp 73.456.789');
        $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk()->assertSee('Rp 73.456.789')->assertSee('73.456.789 \/ thn', false);
        $this->get(route('catalog.show', $asset->slug))->assertOk()
            ->assertSee('Rp 73.456.789')
            ->assertSee('Rp 41.234.567')
            ->assertSee('Simulasi Tarif Sewa BMD')
            ->assertDontSee(self::REPLACEMENT);
    }

    public function test_visible_price_carries_the_negotiable_estimate_note_and_hidden_price_does_not(): void
    {
        $asset = $this->asset(true, multiUnit: true);
        $note = 'Estimasi, dapat dinegosiasi';

        $this->get(route('home'))->assertOk()->assertSee($note);
        $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk()->assertSee($note);
        $this->get(route('catalog.show', $asset->slug))->assertOk()
            ->assertSee($note)
            ->assertSee('Simulasi berdasarkan estimasi; tarif akhir ditetapkan setelah penilaian dan negosiasi.');

        $asset->update(['tampilkan_harga' => false]);

        $this->get(route('home'))->assertOk()->assertDontSee($note);
        $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk()->assertDontSee($note);
        $this->get(route('catalog.show', $asset->slug))->assertOk()
            ->assertDontSee($note)
            ->assertDontSee('Simulasi berdasarkan estimasi');
    }

    public function test_hidden_price_never_reaches_home_catalog_or_detail_output(): void
    {
        $asset = $this->asset(false, multiUnit: true);

        $home = $this->get(route('home'));
        $home->assertOk()->assertDontSee('hubungi UPTD');

        $catalog = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]));
        $catalog->assertOk()->assertDontSee('hubungi UPTD');

        $detail = $this->get(route('catalog.show', $asset->slug));
        $detail->assertOk()
            ->assertSee(self::REPLACEMENT)
            ->assertSee('Tanya via WhatsApp')
            ->assertDontSee('hubungi UPTD')
            ->assertDontSee('Tanya UPTD')
            ->assertDontSee('Simulasi Tarif Sewa BMD')
            ->assertDontSee('id="simulasi-tarif-pokok"', false);

        foreach ($this->forbiddenFigures() as $figure) {
            $catalog->assertDontSee($figure);
            $detail->assertDontSee($figure);
        }
    }

    public function test_hidden_price_is_not_in_the_home_page_when_the_asset_is_featured(): void
    {
        $this->asset(false);

        $home = $this->get(route('home'))->assertOk();

        foreach ($this->forbiddenFigures() as $figure) {
            $home->assertDontSee($figure);
        }
    }

    public function test_hidden_price_is_not_in_the_catalog_map_payload_or_sorting(): void
    {
        $this->asset(false);

        foreach (['terbaru', 'tarif_terendah', 'tarif_tertinggi'] as $sort) {
            $catalog = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA, 'sort' => $sort]))->assertOk();

            foreach ($this->forbiddenFigures() as $figure) {
                $catalog->assertDontSee($figure);
            }
        }
    }

    public function test_hidden_price_leaves_the_catalog_card_and_popup_payload_empty(): void
    {
        $this->asset(false);

        $catalog = $this->get(route('catalog.index', ['kabupaten_kota' => self::KOTA]))->assertOk();

        $catalog->assertSee('"tarif_tampil":false', false)
            ->assertSee('"estimasi_tarif":null', false)
            ->assertSee('"tarif":null', false)
            ->assertDontSee('hubungi UPTD')
            ->assertDontSee('Sesuai Penilaian Resmi');
    }

    public function test_applicant_status_page_still_shows_the_payable_amount_for_a_hidden_price_asset(): void
    {
        $asset = $this->asset(false);
        $user = User::factory()->create(['role' => 'peminat', 'is_active' => true]);

        $booking = Booking::create([
            'kode_booking' => 'BMD-HARGA-01',
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'nama_pemohon' => $user->name,
            'nomor_whatsapp' => '081234567890',
            'email' => $user->email,
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => self::TARIF,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(10),
        ]);

        $this->actingAs($user)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('Rp 73.456.789');
    }

    public function test_admin_form_has_the_toggle_defaulting_to_true_and_saves_false(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $asset = $this->asset(true);

        $component = Livewire::actingAs($admin)
            ->test(EditAsset::class, ['record' => $asset->id])
            ->assertFormFieldExists('tampilkan_harga', fn ($field): bool => $field->getLabel() === 'Tampilkan Harga ke Publik')
            ->assertFormSet(['tampilkan_harga' => true]);

        $component->fillForm(['tampilkan_harga' => false])->call('save')->assertHasNoFormErrors();

        $fresh = $asset->fresh();
        $this->assertFalse($fresh->tampilkan_harga);
        $this->assertEquals(self::TARIF, $fresh->estimasi_tarif_tahunan, 'data harga tetap tersimpan untuk keperluan internal');
    }
}
