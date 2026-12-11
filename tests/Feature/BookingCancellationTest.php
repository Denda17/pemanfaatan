<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\ApplicantRestriction;
use App\Models\Asset;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use App\Services\BookingCancellationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class BookingCancellationTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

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

    private function admin(bool $kepala = false): User
    {
        if ($kepala) {
            User::where('is_kepala_uptd', true)->update(['is_kepala_uptd' => false]);
        }

        return User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => $kepala]);
    }

    /** @param array<string, mixed> $attributes */
    private function booking(string $status = 'document_review', ?string $kepgubDate = null, array $attributes = []): Booking
    {
        $booking = Booking::create($attributes + [
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'pemohon.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ] + $this->identityFields());

        if ($kepgubDate) {
            BookingDocument::create([
                'booking_id' => $booking->id,
                'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id,
                'nomor_dokumen' => '032/Kepgub/2026',
                'tanggal_dokumen' => $kepgubDate,
                'file_path' => 'booking-documents/x.pdf',
                'file_name' => 'x.pdf',
                'file_size' => 100,
                'status_verifikasi' => 'verified',
            ]);
        }

        return $booking;
    }

    private function payFirst(Booking $booking, string $status): void
    {
        BookingPayment::create(['booking_id' => $booking->id, 'termin_ke' => 1, 'status_pembayaran' => $status]);
    }

    private function service(): BookingCancellationService
    {
        return app(BookingCancellationService::class);
    }

    public function test_admin_cancels_with_other_reason_and_everything_is_recorded(): void
    {
        $admin = $this->admin();
        $booking = $this->booking('field_survey', null, ['tipe_pemohon' => 'badan_usaha', 'nib' => '8120012345678', 'npwp' => '0123456789012000', 'nik_penanggung_jawab' => '3273010101900001', 'nik' => null]);

        $restriction = $this->service()->cancel($booking, $admin, 'alasan_lain', 'Peminat tidak kooperatif saat survei.');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame('aktif', $restriction->status);
        $this->assertSame($booking->asset_id, $restriction->asset_id);
        $this->assertSame($booking->id, $restriction->booking_id);
        $this->assertSame('8120012345678', $restriction->nib);
        $this->assertSame('0123456789012000', $restriction->npwp);
        $this->assertSame('3273010101900001', $restriction->nik_penanggung_jawab);
        $this->assertSame($booking->email, $restriction->email);
        $this->assertSame($admin->id, $restriction->cancelled_by);
        $this->assertSame(1, ApplicantRestriction::active()->count());

        $history = $booking->statusHistories()->first();
        $this->assertSame('cancelled', $history->to_status);
        $this->assertSame('field_survey', $history->from_status);
        $this->assertSame('petugas', $history->source);
        $this->assertSame($admin->id, $history->user_id);
        $this->assertStringContainsString('Peminat tidak kooperatif', $history->reason);

        Notification::assertSentOnDemandTimes(BookingStatusChangedNotification::class, 1);
    }

    public function test_cancellation_email_mentions_the_reason_without_the_forbidden_word(): void
    {
        $booking = $this->booking('approved', '2026-03-10');
        Carbon::setTestNow($booking->fresh()->signingDeadline()->copy()->addDay());

        $this->service()->cancel($booking, $this->admin(), 'batal_demi_hukum', null);

        Notification::assertSentOnDemand(BookingStatusChangedNotification::class, function ($n) {
            $text = implode(' ', $n->toMail(new \stdClass)->introLines);

            return str_contains($text, 'batas waktu penandatanganan') && str_contains($text, 'administrasi UPTD')
                && ! str_contains(strtolower($text), 'blacklist');
        });
    }

    public function test_legal_cancellation_is_rejected_before_the_deadline_and_accepted_after(): void
    {
        $admin = $this->admin();
        $booking = $this->booking('approved', '2026-03-10');
        Carbon::setTestNow($booking->fresh()->signingDeadline()->copy()->subDay());

        try {
            $this->service()->cancel($booking, $admin, 'batal_demi_hukum', null);
            $this->fail('Seharusnya ditolak.');
        } catch (\DomainException) {
            $this->assertSame('approved', $booking->fresh()->status);
            $this->assertSame(0, ApplicantRestriction::count());
        }

        Carbon::setTestNow($booking->fresh()->signingDeadline()->copy()->addDay());
        $restriction = $this->service()->cancel($booking, $admin, 'batal_demi_hukum', null);

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertNull($restriction->catatan);
        $this->assertSame('batal_demi_hukum', $restriction->kategori_alasan);
    }

    public function test_other_reason_requires_a_note(): void
    {
        $booking = $this->booking();

        $this->expectException(\DomainException::class);

        try {
            $this->service()->cancel($booking, $this->admin(), 'alasan_lain', '   ');
        } finally {
            $this->assertSame('document_review', $booking->fresh()->status);
            $this->assertSame(0, ApplicantRestriction::count());
        }
    }

    public function test_first_deposit_pending_or_paid_blocks_cancellation_but_a_waiting_one_does_not(): void
    {
        $admin = $this->admin();

        foreach (['pending_verifikasi', 'lunas'] as $status) {
            $booking = $this->booking('approved');
            $this->payFirst($booking, $status);

            $this->assertFalse($this->service()->canCancel($booking, $admin));
            $this->assertThrows(
                fn () => $this->service()->cancel($booking, $admin, 'alasan_lain', 'Catatan yang cukup panjang.'),
                \DomainException::class
            );
            $this->assertSame('approved', $booking->fresh()->status);

            Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $booking->id])
                ->assertActionHidden('batalkan_pengajuan');
        }

        $open = $this->booking('approved');
        $this->payFirst($open, 'menunggu_pembayaran');
        $this->assertTrue($this->service()->canCancel($open, $admin));
    }

    public function test_non_cancellable_statuses_are_refused(): void
    {
        $admin = $this->admin();

        foreach (['contract_signed', 'rejected', 'expired', 'cancelled'] as $status) {
            $booking = $this->booking($status);

            $this->assertThrows(
                fn () => $this->service()->cancel($booking, $admin, 'alasan_lain', 'Catatan yang cukup panjang.'),
                \DomainException::class
            );
            $this->assertSame($status, $booking->fresh()->status);
        }

        $this->assertSame(0, ApplicantRestriction::count());
    }

    public function test_kepala_and_non_admin_can_neither_see_nor_call_the_action(): void
    {
        $booking = $this->booking();
        $kepala = $this->admin(true);
        $peminat = User::factory()->create(['role' => 'peminat']);

        Livewire::actingAs($kepala)->test(EditBooking::class, ['record' => $booking->id])
            ->assertActionHidden('batalkan_pengajuan');

        $this->assertThrows(fn () => $this->service()->cancel($booking, $kepala, 'alasan_lain', 'Catatan yang cukup panjang.'), \DomainException::class);
        $this->assertThrows(fn () => $this->service()->cancel($booking, $peminat, 'alasan_lain', 'Catatan yang cukup panjang.'), \DomainException::class);
        $this->assertSame('document_review', $booking->fresh()->status);
    }

    public function test_admin_runs_the_filament_action_and_legal_option_depends_on_the_deadline(): void
    {
        $admin = $this->admin();
        $booking = $this->booking();

        $component = Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $booking->id])
            ->assertActionVisible('batalkan_pengajuan')
            ->callAction('batalkan_pengajuan', ['kategori_alasan' => 'alasan_lain', 'catatan' => ''])
            ->assertHasActionErrors(['catatan']);

        $component->callAction('batalkan_pengajuan', ['kategori_alasan' => 'alasan_lain', 'catatan' => 'Dokumen terbukti dipalsukan.'])
            ->assertHasNoActionErrors()
            ->assertNotified('Pengajuan Dibatalkan');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(1, ApplicantRestriction::active()->count());
    }

    public function test_the_general_status_select_never_offers_cancelled(): void
    {
        foreach (array_keys(Booking::ADMIN_STATUS_TRANSITIONS) as $status) {
            $this->assertNotContains('cancelled', Booking::ADMIN_STATUS_TRANSITIONS[$status]);
        }

        $booking = $this->booking('approved');
        $this->assertFalse($booking->canAdminTransitionTo('cancelled'));
    }

    public function test_cancelling_releases_the_asset_and_multi_unit_units(): void
    {
        $admin = $this->admin();
        $single = $this->booking('pending');
        $this->service()->cancel($single, $admin, 'alasan_lain', 'Catatan yang cukup panjang.');
        $this->assertSame('tersedia', $single->asset->fresh()->status_ketersediaan);

        $asset = Asset::factory()->create(['tipe_aset' => 'kompleks_multi_unit', 'status_ketersediaan' => 'proses_booking']);
        $unit = AssetUnit::create([
            'asset_id' => $asset->id, 'nomor_unit' => 'C1', 'blok' => 'C', 'kategori_zona' => 'basic',
            'kategori_label' => 'Basic', 'tarif_tahunan' => 1000000, 'status_ketersediaan' => 'proses_booking',
        ]);
        $multi = $this->booking('pending', null, ['asset_id' => $asset->id, 'asset_unit_id' => $unit->id, 'selected_unit_ids' => [$unit->id]]);

        $this->service()->cancel($multi, $admin, 'alasan_lain', 'Catatan yang cukup panjang.');

        $this->assertSame('tersedia', $unit->fresh()->status_ketersediaan);
    }

    public function test_rejected_and_expired_do_not_create_restrictions(): void
    {
        $admin = $this->admin();
        $rejected = $this->booking('pending');
        $expired = $this->booking('pending');

        $this->actingAs($admin);
        $rejected->update(['status' => 'rejected']);
        $expired->update(['status' => 'expired']);

        $this->assertSame(0, ApplicantRestriction::count());
    }
}
