<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Sewa sebagian: total luas yang disewa tidak boleh melebihi luas objek yang tercatat, sisa luas tetap dapat
 * ditawarkan, dan peminat sebagian hanya bersaing (beauty contest) bila permintaan mereka tidak muat bersama.
 */
class PartialLeaseCapacityTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;
    use SettlesFirstPayment;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function partialAsset(): Asset
    {
        return Asset::factory()->create([
            'bentuk_objek' => 'Tanah',
            'tipe_aset' => 'tunggal',
            'terima_sewa_sebagian' => true,
            'luas_tanah' => 1000,
            'luas_bangunan' => 0,
            'status_ketersediaan' => 'tersedia',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function booking(Asset $asset, ?float $area, string $status = 'pending', array $overrides = []): Booking
    {
        $user = User::factory()->create(['role' => 'peminat']);

        return Booking::create(array_merge([
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'nama_pemohon' => 'Pemohon '.$user->id,
            'email' => $user->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_instansi' => 'Perorangan',
            'rencana_peruntukan' => 'Usaha',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'luas_diminta' => $area,
            'keterangan_lokasi_sebagian' => $area ? 'Sisi '.$user->id : null,
            'status' => $status,
            'tanggal_booking' => now(),
        ], $overrides));
    }

    private function completeDocuments(Booking $booking): void
    {
        foreach (BookingRequirement::whereIn('kode', $booking->getRequiredRequirementCodes())->get() as $requirement) {
            BookingDocument::create([
                'booking_id' => $booking->id,
                'booking_requirement_id' => $requirement->id,
                'file_path' => 'dokumen_'.$requirement->kode.'.pdf',
                'status_verifikasi' => 'pending',
            ]);
        }
    }

    private function adminDocument(Booking $booking, string $kode, ?string $number = null, ?string $date = null): void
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
     * Siapkan berkas penandatanganan lalu tandatangani lewat model (gerbang admin diuji terpisah).
     */
    private function sign(Booking $booking, ?string $pksDate = null): void
    {
        $this->adminDocument($booking, 'REQ_KEPUTUSAN_GUBERNUR', 'KG/'.$booking->id, now()->subDays(5)->toDateString());
        $this->adminDocument($booking, 'REQ_PERJANJIAN_SEWA', 'PKS/'.$booking->id, $pksDate ?? now()->toDateString());
        $this->settleFirstPayment($booking);
        $booking->update(['status' => 'contract_signed']);
    }

    private function submitAs(User $user, Asset $asset, ?string $area): TestResponse
    {
        return $this->actingAs($user)->post(route('booking.store', $asset->slug), array_filter([
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Pendatang Baru',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'luas_diminta' => $area,
            'keterangan_lokasi_sebagian' => $area ? 'Sisi barat' : null,
        ], fn ($value) => $value !== null));
    }

    public function test_partly_rented_asset_stays_available_for_the_remaining_area_only(): void
    {
        $asset = $this->partialAsset();
        $this->sign($this->booking($asset, 400, 'approved'));

        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
        $this->assertNull($asset->fresh()->booking_deadline_at);
        $this->assertEquals(400, $asset->fresh()->committedArea());
        $this->assertEquals(600, $asset->fresh()->remainingArea());

        $this->get(route('catalog.show', $asset->slug))->assertOk()->assertSee('600');

        $newcomer = User::factory()->create(['role' => 'peminat']);

        $this->submitAs($newcomer, $asset, '601')->assertSessionHasErrors('luas_diminta');
        $this->assertSame(0, Booking::where('user_id', $newcomer->id)->count());

        $this->submitAs($newcomer, $asset, null)->assertSessionHasErrors('luas_diminta');
        $this->assertSame(0, Booking::where('user_id', $newcomer->id)->count());

        $this->submitAs($newcomer, $asset, '600')->assertSessionHasNoErrors();
        $this->assertEquals(600, Booking::where('user_id', $newcomer->id)->firstOrFail()->luas_diminta);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);
    }

    public function test_asset_is_fully_rented_once_the_whole_area_is_committed(): void
    {
        $asset = $this->partialAsset();
        $this->sign($this->booking($asset, 400, 'approved'));
        $this->sign($this->booking($asset, 600, 'approved'));

        $this->assertEquals(0, $asset->fresh()->remainingArea());
        $this->assertSame('tersewa', $asset->fresh()->status_ketersediaan);

        $this->submitAs(User::factory()->create(['role' => 'peminat']), $asset, '1')->assertSessionHas('error');
    }

    public function test_whole_asset_lease_without_area_is_fully_rented(): void
    {
        $asset = $this->partialAsset();
        $this->sign($this->booking($asset, null, 'approved'));

        $this->assertEquals(1000, $asset->fresh()->committedArea());
        $this->assertSame('tersewa', $asset->fresh()->status_ketersediaan);
    }

    public function test_requests_that_do_not_fit_together_go_to_beauty_contest_and_one_loses(): void
    {
        $asset = $this->partialAsset();
        $asset->update(['status_ketersediaan' => 'proses_booking', 'booking_opened_at' => now()->subDays(6), 'booking_deadline_at' => now()->subMinute()]);
        $first = $this->booking($asset, 400);
        $second = $this->booking($asset, 700);
        $this->completeDocuments($first);
        $this->completeDocuments($second);

        Booking::evaluateDeadlineForAsset($asset->fresh());

        $this->assertSame('beauty_contest', $first->fresh()->status);
        $this->assertSame('beauty_contest', $second->fresh()->status);

        $first->fresh()->awardBeautyContestWinner(null, 'Nilai tertinggi.');

        $this->assertSame('document_review', $first->fresh()->status);
        $this->assertSame('rejected', $second->fresh()->status);
    }

    public function test_requests_that_fit_together_skip_the_contest_and_each_gets_its_own_lease(): void
    {
        $asset = $this->partialAsset();
        $asset->update(['status_ketersediaan' => 'proses_booking', 'booking_opened_at' => now()->subDays(6), 'booking_deadline_at' => now()->subMinute()]);
        $first = $this->booking($asset, 400);
        $second = $this->booking($asset, 500);
        $this->completeDocuments($first);
        $this->completeDocuments($second);

        Booking::evaluateDeadlineForAsset($asset->fresh());

        $this->assertSame('document_review', $first->fresh()->status);
        $this->assertSame('document_review', $second->fresh()->status);
        $this->assertSame('none', $first->fresh()->beauty_contest_status);

        $this->sign($first->fresh());
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan, 'Peminat kedua masih berproses.');
        $this->sign($second->fresh());

        $this->assertSame(2, AssetPemanfaatan::where('asset_id', $asset->id)->count());
        $this->assertEquals(100, $asset->fresh()->remainingArea());
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
    }

    public function test_signing_is_blocked_when_it_would_exceed_the_asset_area(): void
    {
        $asset = $this->partialAsset();
        $this->sign($this->booking($asset, 600, 'approved'));

        $second = $this->booking($asset, 600, 'approved');
        $this->adminDocument($second, 'REQ_KEPUTUSAN_GUBERNUR', 'KG/'.$second->id, now()->subDays(5)->toDateString());
        $this->adminDocument($second, 'REQ_PERJANJIAN_SEWA', 'PKS/'.$second->id, now()->toDateString());
        $this->settleFirstPayment($second);

        $this->assertStringContainsString('melebihi sisa luas', (string) $second->fresh()->transitionBlockReason('contract_signed'));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $second->id])
            ->fillForm(['status' => 'contract_signed'])
            ->call('save');

        $this->assertSame('approved', $second->fresh()->status);
        $this->assertSame(0, AssetPemanfaatan::where('booking_id', $second->id)->count());

        $second->update(['luas_diminta' => 400]);
        $this->assertNull($second->fresh()->transitionBlockReason('contract_signed'));
    }

    public function test_admin_cannot_raise_the_area_beyond_the_asset_total(): void
    {
        $asset = $this->partialAsset();
        $this->sign($signed600 = $this->booking($asset, 600, 'approved'));
        $this->sign($signed400 = $this->booking($asset, 400, 'approved'));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        // Mengubah PKS yang sudah berjalan tidak boleh membuat total melebihi luas objek.
        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $signed400->id])
            ->fillForm(['luas_diminta' => 500])
            ->call('save')
            ->assertHasFormErrors(['luas_diminta']);
        $this->assertEquals(400, $signed400->fresh()->luas_diminta);

        // Menaikkan luas sekaligus menandatangani dalam satu simpanan juga ditolak.
        $asset2 = $this->partialAsset();
        $this->sign($this->booking($asset2, 400, 'approved'));
        $pending = $this->booking($asset2, 300, 'approved');
        $this->adminDocument($pending, 'REQ_KEPUTUSAN_GUBERNUR', 'KG/'.$pending->id, now()->subDays(5)->toDateString());
        $this->adminDocument($pending, 'REQ_PERJANJIAN_SEWA', 'PKS/'.$pending->id, now()->toDateString());
        $this->settleFirstPayment($pending);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $pending->id])
            ->fillForm(['luas_diminta' => 700, 'status' => 'contract_signed'])
            ->call('save')
            ->assertHasFormErrors(['luas_diminta']);
        $this->assertSame('approved', $pending->fresh()->status);
        $this->assertEquals(300, $pending->fresh()->luas_diminta);

        // Luas yang masih muat diterima.
        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $pending->id])
            ->fillForm(['luas_diminta' => 600])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEquals(600, $pending->fresh()->luas_diminta);
    }

    public function test_any_admin_can_send_overlapping_partial_requests_to_beauty_contest_and_award_a_winner(): void
    {
        $asset = $this->partialAsset();
        $first = $this->booking($asset, 400, 'field_survey');
        $second = $this->booking($asset, 500, 'document_review');
        $unrelated = $this->booking($asset, 100, 'document_review');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);

        // Muat bersama, jadi tidak ada seleksi otomatis; tombol tersedia bagi admin biasa.
        $this->assertTrue($first->fresh()->canSendToBeautyContest());

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $first->id])
            ->callAction('kirim_ke_bc', data: ['permohonan_lain' => [$second->id], 'alasan' => 'Lokasi sisi timur sama-sama diminta.'])
            ->assertHasNoActionErrors();

        $this->assertSame('beauty_contest', $first->fresh()->status);
        $this->assertSame('beauty_contest', $second->fresh()->status);
        $this->assertSame('document_review', $unrelated->fresh()->status, 'Yang tidak dipilih tidak tersentuh.');
        $this->assertStringContainsString(
            'Lokasi sisi timur sama-sama diminta.',
            (string) $first->statusHistories()->value('reason')
        );

        // Alur jadwal dan pemenang yang sama dengan seleksi otomatis.
        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $first->id])
            ->callAction('tetapkan_pemenang_bc', data: ['beauty_contest_berita_acara_path' => UploadedFile::fake()->create('berita-acara.pdf', 100, 'application/pdf'), 'catatan_admin' => 'Nilai tertinggi.'])
            ->assertHasNoActionErrors();

        $this->assertSame('document_review', $first->fresh()->status);
        $this->assertSame('rejected', $second->fresh()->status);
        $this->assertSame('document_review', $unrelated->fresh()->status);
    }

    public function test_send_to_beauty_contest_is_limited_to_partial_requests_before_governor_approval(): void
    {
        $partial = $this->partialAsset();
        $approved = $this->booking($partial, 300, 'approved');
        $other = $this->booking($partial, 300, 'document_review');
        $this->assertFalse($approved->fresh()->canSendToBeautyContest(), 'Sudah melewati persetujuan Gubernur.');
        $this->assertFalse($other->fresh()->canSendToBeautyContest(), 'Hanya ada pesaing yang sudah disetujui.');

        $regular = Asset::factory()->create(['terima_sewa_sebagian' => false, 'tipe_aset' => 'tunggal']);
        $a = $this->booking($regular, null, 'document_review');
        $this->booking($regular, null, 'document_review');
        $this->assertFalse($a->fresh()->canSendToBeautyContest(), 'Aset biasa sudah otomatis.');

        $this->expectException(\DomainException::class);
        $other->fresh()->sendToBeautyContest([$approved->id], 'Uji alasan panjang.');
    }

    public function test_catalog_and_home_show_the_remaining_area_and_count_partly_rented_assets(): void
    {
        $asset = $this->partialAsset();
        Asset::query()->update(['is_featured' => false]); // beranda hanya memuat 6 aset unggulan; dibatalkan oleh transaksi tes
        Asset::whereKey($asset->id)->update(['is_featured' => true]); // lewat query: pabrik bisa mengisi true sehingga update() model tidak menulis apa pun
        $beforeTersewa = $this->get(route('home'))->viewData('totalTersewa');

        $this->assertNull($asset->fresh()->partial_lease_label);
        $this->get(route('catalog.index'))->assertDontSee('Sebagian disewa');

        $this->sign($this->booking($asset, 400, 'approved'));

        $this->assertSame('Sebagian disewa · sisa 600 m²', $asset->fresh()->partial_lease_label);
        $this->get(route('catalog.index'))->assertOk()->assertSee('Sebagian disewa · sisa 600 m²');

        $home = $this->get(route('home'))->assertOk();
        $home->assertSee('Sebagian disewa · sisa 600 m²');
        $this->assertSame($beforeTersewa + 1, $home->viewData('totalTersewa'));

        // Setelah seluruh luas disewa, aset dihitung sekali sebagai tersewa dan label sisa hilang.
        $this->sign($this->booking($asset, 600, 'approved'));
        $this->assertNull($asset->fresh()->partial_lease_label);
        $this->assertSame($beforeTersewa + 1, $this->get(route('home'))->viewData('totalTersewa'));
    }

    public function test_area_returns_when_a_partial_lease_expires(): void
    {
        $asset = $this->partialAsset();
        $booking = $this->booking($asset, 400, 'approved');
        $this->sign($booking, now()->subYears(2)->toDateString());
        $this->assertEquals(600, $asset->fresh()->remainingArea());

        Artisan::call('bmd:check-expiring-leases');

        $this->assertSame('selesai', $booking->fresh()->contract->status_perpanjangan);
        $this->assertEquals(1000, $asset->fresh()->remainingArea());
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
    }

    public function test_admin_sees_other_partial_requests_to_check_for_location_overlap(): void
    {
        $asset = $this->partialAsset();
        $mine = $this->booking($asset, 300);
        $other = $this->booking($asset, 200, 'document_review');

        $notice = (string) $mine->fresh()->partialLocationOverlapNotice();

        $this->assertStringContainsString($other->kode_booking, $notice);
        $this->assertStringContainsString('200 m²', $notice);
        $this->assertStringContainsString($mine->kode_booking, (string) $other->fresh()->partialLocationOverlapNotice());
    }
}
