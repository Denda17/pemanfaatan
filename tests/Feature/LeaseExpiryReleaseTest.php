<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Saat sewa berakhir, aset/unit dibebaskan dan tetap bebas: booking lamanya (masih contract_signed)
 * tidak boleh menahan status tersewa atau menghalangi pengajuan baru.
 */
class LeaseExpiryReleaseTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;
    use SettlesFirstPayment;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    private function document(Booking $booking, string $kode, ?string $number = null, ?string $date = null): void
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($booking);
        }

        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', $kode)->firstOrFail()->id,
            'nomor_dokumen' => $number,
            'tanggal_dokumen' => $date,
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? $date : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'verified',
        ]);
    }

    /**
     * Booking yang ditandatangani lewat halaman edit admin sehingga kontrak ikut terbit.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function signedBooking(string $pksDate, array $overrides = [], ?User $applicant = null): Booking
    {
        $booking = Booking::create(array_merge([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => ($applicant ?? $this->applicant)->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => ($applicant ?? $this->applicant)->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_instansi' => 'Perorangan',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(30),
        ], $overrides));

        $this->document($booking, 'REQ_KEPUTUSAN_GUBERNUR', '032/Kepgub/2026', now()->subDays(10)->toDateString());
        $this->document($booking, 'REQ_PERJANJIAN_SEWA', '045/PKS/'.$booking->id, $pksDate);
        $this->settleFirstPayment($booking);

        Livewire::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]))
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'contract_signed'])
            ->call('save');

        $this->assertSame('contract_signed', $booking->fresh()->status);

        return $booking->fresh();
    }

    public function test_expired_lease_frees_the_asset_and_it_stays_free_after_later_syncs(): void
    {
        $booking = $this->signedBooking('2024-01-15');
        $this->assertSame('tersewa', $booking->asset->fresh()->status_ketersediaan);

        Artisan::call('bmd:check-expiring-leases');

        $asset = $booking->asset->fresh();
        $this->assertSame('selesai', $booking->contract->fresh()->status_perpanjangan);
        $this->assertSame('berakhir', $booking->contract->fresh()->kategori_status);
        $this->assertSame('tersedia', $asset->status_ketersediaan);
        $this->assertNull($asset->booking_deadline_at);

        // Dulu: sinkron berikutnya membaca booking contract_signed lalu mengembalikan aset ke tersewa.
        $asset->syncBookingStatus();
        $this->assertSame('tersedia', Asset::find($asset->id)->status_ketersediaan);
    }

    public function test_an_active_lease_keeps_the_asset_rented(): void
    {
        $booking = $this->signedBooking(now()->toDateString());

        Artisan::call('bmd:check-expiring-leases');

        $this->assertSame('aktif', $booking->contract->fresh()->status_perpanjangan);
        $this->assertSame('tersewa', $booking->asset->fresh()->status_ketersediaan);
    }

    public function test_asset_stays_rented_while_another_lease_on_it_is_still_active(): void
    {
        $first = $this->signedBooking('2024-01-15');
        $other = User::factory()->create(['role' => 'peminat']);
        $second = $this->signedBooking(now()->toDateString(), ['asset_id' => $first->asset_id], $other);

        Artisan::call('bmd:check-expiring-leases');

        $this->assertSame('selesai', $first->contract->fresh()->status_perpanjangan);
        $this->assertSame('aktif', $second->contract->fresh()->status_perpanjangan);
        $this->assertSame('tersewa', $first->asset->fresh()->status_ketersediaan);
    }

    public function test_only_the_expired_units_are_freed_on_a_multi_unit_asset(): void
    {
        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'status_ketersediaan' => 'proses_booking']);
        [$expiring, $running] = collect([1, 2])->map(fn (int $n) => AssetUnit::create([
            'asset_id' => $asset->id,
            'nomor_unit' => 'T'.$n,
            'blok' => 'T',
            'kategori_zona' => 'basic',
            'kategori_label' => 'Basic',
            'tarif_tahunan' => 1000000,
            'status_ketersediaan' => 'proses_booking',
        ]))->all();

        $this->signedBooking('2024-01-15', ['asset_id' => $asset->id, 'asset_unit_id' => $expiring->id, 'selected_unit_ids' => [$expiring->id]]);
        $this->signedBooking(now()->toDateString(), ['asset_id' => $asset->id, 'asset_unit_id' => $running->id, 'selected_unit_ids' => [$running->id]], User::factory()->create(['role' => 'peminat']));
        $this->assertSame('tersewa', $expiring->fresh()->status_ketersediaan);

        Artisan::call('bmd:check-expiring-leases');

        $this->assertSame('tersedia', $expiring->fresh()->status_ketersediaan);
        $this->assertSame('tersewa', $running->fresh()->status_ketersediaan);
    }

    public function test_a_freed_unit_can_be_booked_while_another_unit_of_the_same_complex_is_still_rented(): void
    {
        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'status_ketersediaan' => 'proses_booking']);
        [$expiring, $running] = collect([1, 2])->map(fn (int $n) => AssetUnit::create([
            'asset_id' => $asset->id,
            'nomor_unit' => 'T'.$n,
            'blok' => 'T',
            'kategori_zona' => 'basic',
            'kategori_label' => 'Basic',
            'tarif_tahunan' => 1000000,
            'status_ketersediaan' => 'proses_booking',
        ]))->all();

        $this->signedBooking('2024-01-15', ['asset_id' => $asset->id, 'asset_unit_id' => $expiring->id, 'selected_unit_ids' => [$expiring->id]]);
        $this->signedBooking(now()->toDateString(), ['asset_id' => $asset->id, 'asset_unit_id' => $running->id, 'selected_unit_ids' => [$running->id]], User::factory()->create(['role' => 'peminat']));
        $this->assertSame('tersewa', $asset->fresh()->status_ketersediaan, 'Induk tersewa hanya bila seluruh unit tersewa.');

        Artisan::call('bmd:check-expiring-leases');
        $this->assertSame('tersedia', $expiring->fresh()->status_ketersediaan);
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);

        $newcomer = User::factory()->create(['role' => 'peminat']);
        $this->actingAs($newcomer)
            ->post(route('booking.store', $asset->slug), [
                'tipe_pemohon' => 'perorangan',
                ...$this->identityFields('perorangan'),
                'nama_pemohon' => 'Penyewa Baru',
                'nomor_whatsapp' => '081200000001',
                'rencana_peruntukan' => 'Kios minuman',
                'durasi_sewa_tahun' => 1,
                'skema_pembayaran' => 'sekaligus',
                'nilai_sewa_tahunan' => 60000000,
                'selected_units' => [$expiring->id],
            ])->assertSessionMissing('error');

        $this->assertSame(1, Booking::where('user_id', $newcomer->id)->count());
    }

    public function test_a_still_available_unit_can_be_booked_while_another_unit_of_the_complex_is_rented(): void
    {
        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'status_ketersediaan' => 'proses_booking']);
        [$rented, $free] = collect([1, 2])->map(fn (int $n) => AssetUnit::create([
            'asset_id' => $asset->id,
            'nomor_unit' => 'U'.$n,
            'blok' => 'U',
            'kategori_zona' => 'basic',
            'kategori_label' => 'Basic',
            'tarif_tahunan' => 1000000,
            'status_ketersediaan' => $n === 1 ? 'proses_booking' : 'tersedia',
        ]))->all();

        $this->signedBooking(now()->toDateString(), ['asset_id' => $asset->id, 'asset_unit_id' => $rented->id, 'selected_unit_ids' => [$rented->id]]);
        $this->assertSame('tersewa', $rented->fresh()->status_ketersediaan);
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan, 'Induk tetap terbuka selama masih ada unit kosong.');

        $newcomer = User::factory()->create(['role' => 'peminat']);
        $this->actingAs($newcomer)
            ->post(route('booking.store', $asset->slug), [
                'tipe_pemohon' => 'perorangan',
                ...$this->identityFields('perorangan'),
                'nama_pemohon' => 'Penyewa Baru',
                'nomor_whatsapp' => '081200000001',
                'rencana_peruntukan' => 'Kios minuman',
                'durasi_sewa_tahun' => 1,
                'skema_pembayaran' => 'sekaligus',
                'nilai_sewa_tahunan' => 60000000,
                'selected_units' => [$free->id],
            ])->assertSessionMissing('error');

        $this->assertSame(1, Booking::where('user_id', $newcomer->id)->count());
    }

    public function test_former_tenant_can_apply_again_after_the_lease_ended(): void
    {
        $booking = $this->signedBooking('2024-01-15');
        Artisan::call('bmd:check-expiring-leases');
        $asset = $booking->asset->fresh();
        $this->assertSame('tersedia', $asset->status_ketersediaan);

        $this->actingAs($this->applicant)
            ->post(route('booking.store', $asset->slug), [
                'tipe_pemohon' => 'perorangan',
                ...$this->identityFields('perorangan'),
                'nama_pemohon' => 'Pemohon Uji',
                'nomor_whatsapp' => '081234567890',
                'rencana_peruntukan' => 'Perpanjangan usaha',
                'durasi_sewa_tahun' => 1,
                'skema_pembayaran' => 'sekaligus',
                'nilai_sewa_tahunan' => 60000000,
            ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(2, Booking::where('asset_id', $asset->id)->count());
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);
        $this->assertSame(1, AssetPemanfaatan::where('asset_id', $asset->id)->count());
    }
}
