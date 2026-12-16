<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use Database\Seeders\DummyAssetSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\Concerns\ProvidesSkpdData;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Alur lengkap peminat: registrasi akun, login, pengajuan, unggah berkas, proses admin sampai PKS terbit.
 * Sisi peminat memakai rute HTTP nyata; sisi admin memakai halaman edit Filament agar syarat peralihan status ikut teruji.
 */
class FullRentalFlowTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;
    use ProvidesSkpdData;
    use SettlesFirstPayment;

    private User $admin;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->seed(DummyAssetSeeder::class);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function registerAndLogin(): User
    {
        $this->post(route('register.submit'), [
            'name' => 'Peminat Alur',
            'email' => 'peminat.alur@example.test',
            'password' => 'rahasia-123',
            'password_confirmation' => 'rahasia-123',
            'phone' => '081234567890',
            'agree' => '1',
        ])->assertRedirect(route('login'));

        $this->assertGuest();

        $this->post(route('login.submit'), [
            'email' => 'peminat.alur@example.test',
            'password' => 'rahasia-123',
        ]);

        $user = User::where('email', 'peminat.alur@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingPayload(array $overrides = []): array
    {
        return array_merge([
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Peminat Alur',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
        ], $overrides);
    }

    private function uploadApplicantFiles(Booking $booking): void
    {
        $files = [];
        foreach (['REQ_SURAT_PERMOHONAN', 'REQ_SURAT_PERNYATAAN', 'REQ_KTP', 'REQ_NPWP'] as $kode) {
            $files[$kode] = UploadedFile::fake()->create(strtolower($kode).'.pdf', 100, 'application/pdf');
        }

        $this->post(route('booking.upload-all', $booking->kode_booking), ['documents' => $files])
            ->assertSessionHasNoErrors();

        $this->assertSame(4, $booking->documents()->count());
    }

    /**
     * @param  array<string, mixed>  $extra  Isian form lain yang disimpan bersamaan dengan perubahan status.
     */
    private function changeStatus(Booking $booking, string $status, array $extra = []): string
    {
        Livewire::actingAs($this->admin)
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(array_merge(['status' => $status], $extra))
            ->call('save');

        return $booking->fresh()->status;
    }

    private function adminDocument(Booking $booking, string $kode, ?string $number = null, ?string $date = null): BookingDocument
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($booking);
        }

        return BookingDocument::create([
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
     * Sisi admin dari berkas lengkap sampai Keputusan Gubernur terbit (status approved).
     */
    private function processToApproved(Booking $booking): void
    {
        $this->assertSame('document_review', $this->changeStatus($booking, 'document_review'));
        $booking->documents()->update(['status_verifikasi' => 'verified']);

        // Gerbang keterbukaan: survei baru boleh setelah jendela 5 hari kerja objek berakhir.
        if ($deadline = $booking->fresh()->deadline_at) {
            $this->assertSame('document_review', $this->changeStatus($booking, 'field_survey'), 'Jendela belum berakhir');
            Carbon::setTestNow($deadline->copy()->addMinute());
        }

        $this->assertSame('field_survey', $this->changeStatus($booking, 'field_survey'));
        $this->assertSame('negotiation', $this->changeStatus($booking, 'negotiation'));
        $this->assertSame('governor_approval', $this->changeStatus($booking, 'governor_approval'));

        $this->assertSame('governor_approval', $this->changeStatus($booking, 'approved'), 'Kepgub belum ada');
        $this->adminDocument($booking, 'REQ_KEPUTUSAN_GUBERNUR', '032/Kepgub/2026', now()->subDays(5)->toDateString());
        $this->assertSame('approved', $this->changeStatus($booking, 'approved'));
    }

    /**
     * Jalankan sisi admin dari berkas lengkap sampai PKS terbit, sambil menguji setiap gerbang.
     */
    private function processToSignedContract(Booking $booking): void
    {
        $this->processToApproved($booking);

        $this->assertSame('approved', $this->changeStatus($booking, 'contract_signed'), 'PKS dan pembayaran belum ada');

        // PKS ditolak model selama setoran pertama belum lunas.
        try {
            BookingDocument::create([
                'booking_id' => $booking->id,
                'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_PERJANJIAN_SEWA')->firstOrFail()->id,
                'file_path' => 'booking-documents/x.pdf',
                'status_verifikasi' => 'pending',
            ]);
            $this->fail('PKS seharusnya ditolak sebelum setoran pertama lunas.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('lunas', $e->getMessage());
        }

        $this->settleFirstPayment($booking);
        $this->adminDocument($booking, 'REQ_PERJANJIAN_SEWA');
        $this->assertSame('approved', $this->changeStatus($booking, 'contract_signed'), 'PKS belum bernomor dan bertanggal');
        $booking->documents()->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_PERJANJIAN_SEWA'))
            ->update(['nomor_dokumen' => '045/PKS/2026', 'tanggal_dokumen' => now()->toDateString(), 'tanggal_perjanjian' => now()->toDateString()]);

        $this->assertSame('approved', $this->changeStatus($booking, 'contract_signed'), 'nilai sewa PKS belum diisi');
        $this->assertSame('contract_signed', $this->changeStatus($booking, 'contract_signed', ['nilai_sewa_tahunan' => 60000000]));

        $lease = AssetPemanfaatan::where('booking_id', $booking->id)->first();
        $this->assertNotNull($lease, 'PKS terbit harus menerbitkan kontrak yang dipantau.');
        $this->assertSame($booking->user_id, $lease->user_id);
        $this->assertSame('sewa_aktif', $lease->kategori_status);
        $this->assertNotNull($lease->tanggal_akhir);
        $this->assertEquals(60000000, $lease->besaran_sewa_tahunan);
        $this->assertEquals(60000000 * $booking->durasi_sewa_tahun, $lease->total_sewa);
        $this->assertNotNull($booking->estimatedAnnualTariff(), 'aset dummy punya tarif katalog');
        $this->assertEquals($booking->estimatedAnnualTariff(), $lease->estimasi_tarif_tahunan_saat_pks);
    }

    public function test_single_asset_partial_lease_runs_from_registration_to_signed_contract(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();
        $this->assertTrue($asset->acceptsPartialLease());

        $user = $this->registerAndLogin();

        $this->get(route('catalog.show', $asset->slug))->assertOk();

        $this->post(route('booking.store', $asset->slug), $this->bookingPayload([
            'luas_diminta' => 400,
            'keterangan_lokasi_sebagian' => 'Sisi timur dekat jalan',
        ]))->assertSessionHasNoErrors();

        $booking = Booking::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('pending', $booking->status);
        $this->assertEquals(400, $booking->luas_diminta);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);

        $this->actingAs($user)->get(route('booking.status', $booking->kode_booking))->assertOk();
        $this->uploadApplicantFiles($booking);

        $this->processToSignedContract($booking);

        // Perilaku sewa sebagian: 400 dari 1000 m² disewa, sisa 600 m² tetap dapat ditawarkan.
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
        $this->assertEquals(600, $asset->fresh()->remainingArea());
        $this->actingAs($user)->get(route('booking.status', $booking->kode_booking))->assertOk()->assertSee('PKS');
    }

    public function test_partial_area_beyond_the_asset_is_rejected_at_submission(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();
        $user = $this->registerAndLogin();

        $this->post(route('booking.store', $asset->slug), $this->bookingPayload([
            'luas_diminta' => 5000,
            'keterangan_lokasi_sebagian' => 'Terlalu luas',
        ]))->assertSessionHasErrors('luas_diminta');

        $this->assertSame(0, Booking::where('user_id', $user->id)->count());
    }

    public function test_multi_unit_asset_runs_from_registration_to_signed_contract_for_the_chosen_unit_only(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-004')->firstOrFail();
        $units = AssetUnit::where('asset_id', $asset->id)->orderBy('id')->get();
        $this->assertGreaterThan(1, $units->count());
        [$chosen, $other] = [$units[0], $units[1]];

        $user = $this->registerAndLogin();

        $this->post(route('booking.store', $asset->slug), $this->bookingPayload([
            'skema_pembayaran' => 'sekaligus',
            'selected_units' => [$chosen->id],
        ]))->assertSessionHasNoErrors();

        $booking = Booking::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($chosen->id, $booking->asset_unit_id);

        $this->uploadApplicantFiles($booking);
        $this->processToSignedContract($booking);

        $this->assertSame('tersewa', $chosen->fresh()->status_ketersediaan);
        $this->assertNotSame('tersewa', $other->fresh()->status_ketersediaan);
    }

    public function test_installment_scheme_runs_from_registration_to_signed_contract_through_termin_one(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-002')->firstOrFail();
        $user = $this->registerAndLogin();

        $this->post(route('booking.store', $asset->slug), $this->bookingPayload(['skema_pembayaran' => 'bertahap']))
            ->assertSessionHasNoErrors();

        $booking = Booking::where('user_id', $user->id)->firstOrFail();
        $this->uploadApplicantFiles($booking);
        $this->processToApproved($booking);

        $this->assertSame('approved', $this->changeStatus($booking, 'contract_signed'), 'PKS dan termin 1 belum ada');

        // Kode billing belum bisa diminta selama petugas belum menetapkan nilai sewa.
        $this->actingAs($user)->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 1])
            ->assertSessionHas('error');
        $this->assertSame(0, BookingPayment::where('booking_id', $booking->id)->count());

        // Petugas menetapkan nilai sewa: 60 jt/tahun x 2 tahun bertahap x faktor 120% = 72 jt untuk Termin 1.
        $this->assertSame('approved', $this->changeStatus($booking, 'approved', ['nilai_sewa_tahunan' => 60000000]));
        $this->actingAs($user)->get(route('booking.status', $booking->kode_booking))
            ->assertOk()->assertSee('Nominal yang harus disetor: Rp 72.000.000')->assertSee('Minta Kode Billing');

        $this->actingAs($user)->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 1])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();

        $manager = fn () => Livewire::actingAs($this->admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class]);

        $manager()->callTableAction('terbitkan_kode_bayar', $payment, data: [
            'kode_pembayaran' => 'BILL-0001',
            'nomor_surat' => '900/123/UPTD',
            'tanggal_surat' => '2026-12-09',
            'kode_bayar_file_path' => UploadedFile::fake()->create('surat-pemberitahuan.pdf', 50, 'application/pdf'),
        ])->assertHasNoTableActionErrors();

        $this->actingAs($user)->post(route('booking.upload-termin', $booking->kode_booking), [
            'termin_ke' => 1,
            'bukti_file' => UploadedFile::fake()->create('bukti-termin-1.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $payment->refresh();
        $this->assertSame('pending_verifikasi', $payment->status_pembayaran);
        $this->assertEquals(72000000, $payment->nominal_kewajiban);
        $this->assertSame('approved', $this->changeStatus($booking, 'contract_signed'), 'termin 1 belum disahkan');

        $manager()->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 72000000]);

        $this->adminDocument($booking, 'REQ_PERJANJIAN_SEWA', '045/PKS/2026', now()->toDateString());
        $this->assertSame('contract_signed', $this->changeStatus($booking, 'contract_signed'));
        $this->assertSame('tersewa', $asset->fresh()->status_ketersediaan);
    }

    public function test_rejection_midway_records_the_reason_and_reopens_the_asset(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-003')->firstOrFail();
        $user = $this->registerAndLogin();

        $this->post(route('booking.store', $asset->slug), $this->bookingPayload())->assertSessionHasNoErrors();

        $booking = Booking::where('user_id', $user->id)->firstOrFail();
        $this->uploadApplicantFiles($booking);
        $this->assertSame('document_review', $this->changeStatus($booking, 'document_review'));
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);

        Livewire::actingAs($this->admin)
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'rejected', 'alasan_penolakan' => 'Peruntukan tidak sesuai.'])
            ->call('save');

        $this->assertSame('rejected', $booking->fresh()->status);
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);

        $this->actingAs($user)->get(route('booking.status', $booking->kode_booking))->assertOk()->assertSee('Peruntukan tidak sesuai.');
    }
}
