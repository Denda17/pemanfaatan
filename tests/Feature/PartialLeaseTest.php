<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Models\Asset;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class PartialLeaseTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    private function land(bool $acceptsPartial): Asset
    {
        return Asset::factory()->create([
            'status_ketersediaan' => 'tersedia',
            'bentuk_objek' => 'Tanah',
            'tipe_aset' => 'tunggal',
            'luas_tanah' => 1000,
            'luas_bangunan' => 0,
            'terima_sewa_sebagian' => $acceptsPartial,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(array $extra = []): array
    {
        return array_merge([
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Pemohon Sebagian',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Parkir dan kios kecil',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
        ], $extra);
    }

    public function test_form_shows_partial_fields_only_for_assets_that_accept_it(): void
    {
        $accepting = $this->land(true);
        $regular = $this->land(false);

        $this->actingAs($this->applicant)->get(route('catalog.show', $accepting->slug))
            ->assertOk()->assertSee('name="luas_diminta"', false);

        $this->actingAs($this->applicant)->get(route('catalog.show', $regular->slug))
            ->assertOk()->assertDontSee('name="luas_diminta"', false);
    }

    public function test_partial_request_is_stored_on_accepting_asset(): void
    {
        $asset = $this->land(true);

        $this->actingAs($this->applicant)
            ->post(route('booking.store', $asset->slug), $this->payload([
                'luas_diminta' => '250.5',
                'keterangan_lokasi_sebagian' => 'Sisi depan menghadap jalan',
            ]))
            ->assertSessionHasNoErrors();

        $booking = Booking::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('250.50', $booking->luas_diminta);
        $this->assertSame('Sisi depan menghadap jalan', $booking->keterangan_lokasi_sebagian);
    }

    public function test_whole_asset_request_leaves_partial_fields_empty(): void
    {
        $asset = $this->land(true);

        $this->actingAs($this->applicant)->post(route('booking.store', $asset->slug), $this->payload())
            ->assertSessionHasNoErrors();

        $booking = Booking::where('asset_id', $asset->id)->firstOrFail();
        $this->assertNull($booking->luas_diminta);
        $this->assertNull($booking->keterangan_lokasi_sebagian);
    }

    public function test_requested_area_cannot_exceed_asset_area_and_needs_a_location_note(): void
    {
        $asset = $this->land(true);

        $this->actingAs($this->applicant)
            ->post(route('booking.store', $asset->slug), $this->payload(['luas_diminta' => '1000.01', 'keterangan_lokasi_sebagian' => 'Sisi depan']))
            ->assertSessionHasErrors('luas_diminta');

        $this->actingAs($this->applicant)
            ->post(route('booking.store', $asset->slug), $this->payload(['luas_diminta' => '300']))
            ->assertSessionHasErrors('keterangan_lokasi_sebagian');

        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());
    }

    public function test_partial_request_is_rejected_for_assets_that_do_not_accept_it(): void
    {
        $asset = $this->land(false);

        $this->actingAs($this->applicant)
            ->post(route('booking.store', $asset->slug), $this->payload(['luas_diminta' => '100', 'keterangan_lokasi_sebagian' => 'Sisi depan']))
            ->assertSessionHasErrors('luas_diminta');

        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());
    }

    public function test_multi_unit_assets_never_accept_partial_lease_even_when_flagged(): void
    {
        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'terima_sewa_sebagian' => true, 'status_ketersediaan' => 'tersedia']);
        AssetUnit::create(['asset_id' => $asset->id, 'nomor_unit' => 'A1', 'blok' => 'A', 'kategori_zona' => 'basic', 'kategori_label' => 'Basic', 'tarif_tahunan' => 1000000, 'status_ketersediaan' => 'tersedia']);

        $this->assertFalse($asset->fresh()->acceptsPartialLease());
    }

    public function test_building_assets_use_building_area_as_the_limit(): void
    {
        $building = Asset::factory()->make(['bentuk_objek' => 'Gedung', 'luas_tanah' => 900, 'luas_bangunan' => 400]);
        $land = Asset::factory()->make(['bentuk_objek' => 'Tanah', 'luas_tanah' => 900, 'luas_bangunan' => 400]);

        $this->assertSame(400.0, $building->maxPartialArea());
        $this->assertSame(900.0, $land->maxPartialArea());
    }

    public function test_admin_can_toggle_partial_lease_and_asset_type_uses_uniform_value(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $asset = $this->land(false);

        Livewire::actingAs($admin)
            ->test(EditAsset::class, ['record' => $asset->id])
            ->fillForm(['tipe_aset' => 'tunggal', 'terima_sewa_sebagian' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($asset->fresh()->terima_sewa_sebagian);

        Livewire::actingAs($admin)
            ->test(EditAsset::class, ['record' => $asset->id])
            ->fillForm(['tipe_aset' => 'kompleks_multi_unit'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('kompleks_multi_unit', $asset->fresh()->tipe_aset);
    }
}
