<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\ApplicantRestriction;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use Database\Seeders\DummyAssetSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

/**
 * Alur beauty contest utuh: dua peminat mendaftar pada objek yang sama lewat rute HTTP nyata, batas 5 hari kerja
 * lewat, seleksi dijadwalkan dan pemenang ditetapkan lewat halaman admin Filament, lalu pemenang diproses sampai
 * PKS terbit dan kontrak tercatat. Peserta yang kalah ditolak dan tidak dapat dipulihkan.
 */
class BeautyContestFullFlowTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;
    use SettlesFirstPayment;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->seed(DummyAssetSeeder::class);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Daftarkan akun lewat formulir, masuk, ajukan sewa, dan unggah berkas lengkap. Mengembalikan booking-nya.
     */
    private function applyAsNewApplicant(Asset $asset, string $name, string $email): Booking
    {
        $this->post(route('register.submit'), [
            'name' => $name,
            'email' => $email,
            'password' => 'rahasia-123',
            'password_confirmation' => 'rahasia-123',
            'phone' => '081234567890',
            'agree' => '1',
        ])->assertRedirect(route('login'));

        $this->post(route('login.submit'), ['email' => $email, 'password' => 'rahasia-123']);
        $user = User::where('email', $email)->firstOrFail();
        $this->assertAuthenticatedAs($user);

        $this->post(route('booking.store', $asset->slug), [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => $name,
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner '.$name,
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ])->assertSessionHasNoErrors();

        $booking = Booking::where('user_id', $user->id)->firstOrFail();

        $files = [];
        foreach (['REQ_SURAT_PERMOHONAN', 'REQ_SURAT_PERNYATAAN', 'REQ_KTP', 'REQ_NPWP'] as $kode) {
            $files[$kode] = UploadedFile::fake()->create(strtolower($kode).'.pdf', 100, 'application/pdf');
        }
        $this->post(route('booking.upload-all', $booking->kode_booking), ['documents' => $files])->assertSessionHasNoErrors();

        $this->post(route('logout'));
        $this->assertGuest();

        return $booking->fresh();
    }

    private function editAsPetugas(Booking $booking): Testable
    {
        $petugas = User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);

        return Livewire::actingAs($petugas)->test(EditBooking::class, ['record' => $booking->id]);
    }

    private function editAsAdmin(Booking $booking): Testable
    {
        return Livewire::actingAs($this->admin)->test(EditBooking::class, ['record' => $booking->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function changeStatus(Booking $booking, string $status, array $extra = []): string
    {
        $this->editAsAdmin($booking)->fillForm(array_merge(['status' => $status], $extra))->call('save');

        return $booking->fresh()->status;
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

    public function test_two_applicants_go_through_beauty_contest_and_the_winner_gets_a_signed_contract(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();

        $winner = $this->applyAsNewApplicant($asset, 'Calon Pemenang', 'pemenang@example.test');
        $loser = $this->applyAsNewApplicant($asset, 'Calon Kalah', 'kalah@example.test');

        // Berkas lengkap otomatis memajukan pengajuan ke verifikasi berkas.
        $this->assertSame('document_review', $winner->status);
        $this->assertSame('document_review', $loser->status);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);

        // Batas 5 hari kerja berakhir: kedua peminat berkasnya lengkap, jadi masuk seleksi.
        Carbon::setTestNow($asset->fresh()->booking_deadline_at->copy()->addMinute());
        $this->artisan('bmd:check-booking-deadlines')->assertExitCode(0);

        $this->assertSame('beauty_contest', $winner->fresh()->status);
        $this->assertSame('beauty_contest', $loser->fresh()->status);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);

        // Seleksi belum dijadwalkan dan tidak bisa dimajukan manual.
        $this->assertSame('beauty_contest', $this->changeStatus($winner, 'field_survey'));

        $this->editAsAdmin($winner)->callAction('jadwalkan_bc', data: [
            'beauty_contest_scheduled_at' => now()->addWeekdays(2)->setTime(9, 30)->toDateTimeString(),
            'beauty_contest_location' => 'Ruang Rapat UPTD',
            'beauty_contest_notes' => 'Siapkan paparan 30 menit.',
        ])->assertHasNoActionErrors();

        foreach ([$winner, $loser] as $booking) {
            $fresh = $booking->fresh();
            $this->assertSame('scheduled', $fresh->beauty_contest_status);
            $this->assertSame('Ruang Rapat UPTD', $fresh->beauty_contest_location);
        }

        // Penetapan pemenang: yang menang ke verifikasi berkas, yang lain ditolak.
        $this->editAsAdmin($winner)->callAction('tetapkan_pemenang_bc', data: [
            'beauty_contest_berita_acara_path' => UploadedFile::fake()->create('berita-acara.pdf', 100, 'application/pdf'),
            'catatan_admin' => 'Nilai tertinggi.',
        ])->assertHasNoActionErrors();

        $winner = $winner->fresh();
        $loser = $loser->fresh();
        $this->assertSame('document_review', $winner->status);
        $this->assertTrue($winner->is_beauty_contest_winner);
        $this->assertSame('completed', $winner->beauty_contest_status);
        $this->assertSame('rejected', $loser->status);
        $this->assertFalse((bool) $loser->is_beauty_contest_winner);
        $this->assertNotEmpty($loser->alasan_penolakan);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan, 'Aset belum tersewa sebelum PKS.');

        // Pemenang diproses sampai PKS terbit, melewati setiap gerbang.
        $winner->documents()->update(['status_verifikasi' => 'verified']);
        $this->assertSame('field_survey', $this->changeStatus($winner, 'field_survey'));
        $this->assertSame('negotiation', $this->changeStatus($winner, 'negotiation'));
        $this->assertSame('governor_approval', $this->changeStatus($winner, 'governor_approval'));
        $this->adminDocument($winner, 'REQ_KEPUTUSAN_GUBERNUR', '032/Kepgub/2026', now()->subDays(5)->toDateString());
        $this->assertSame('approved', $this->changeStatus($winner, 'approved'));
        $this->adminDocument($winner, 'REQ_PERJANJIAN_SEWA', '045/PKS/2026', now()->toDateString());
        $this->settleFirstPayment($winner);
        $this->assertSame('approved', $this->changeStatus($winner, 'contract_signed'), 'nilai sewa PKS belum diisi');
        $this->assertSame('contract_signed', $this->changeStatus($winner, 'contract_signed', ['nilai_sewa_tahunan' => 60000000]));

        // Kontrak terbit untuk pemenang saja dan aset tersewa.
        $lease = AssetPemanfaatan::where('booking_id', $winner->id)->first();
        $this->assertNotNull($lease);
        $this->assertSame($winner->user_id, $lease->user_id);
        $this->assertSame(0, AssetPemanfaatan::where('booking_id', $loser->id)->count());
        $this->assertSame('tersewa', $asset->fresh()->status_ketersediaan);

        // Peserta yang kalah tidak dapat dipulihkan, baik lewat aturan model maupun layar admin.
        $this->assertStringContainsString('beauty contest', (string) $loser->restoreBlockReason());
        $this->assertSame('rejected', $this->changeStatus($loser, 'document_review'));

        // Halaman status kedua pihak tetap tampil, dan pemohon yang kalah melihat penjelasan.
        $this->actingAs($winner->user)->get(route('booking.status', $winner->kode_booking))->assertOk()->assertSee('PKS');
        $this->actingAs($loser->user)->get(route('booking.status', $loser->kode_booking))->assertOk()->assertSee('Beauty Contest');

        foreach ([[$winner, 'contract_signed'], [$loser, 'rejected']] as [$booking, $finalStatus]) {
            Notification::assertSentOnDemand(
                BookingStatusChangedNotification::class,
                fn (BookingStatusChangedNotification $notification, array $channels, object $notifiable): bool => $notification->booking->is($booking)
                    && $notification->status === $finalStatus
                    && array_key_exists($booking->email, $notifiable->routes['mail'])
            );
        }
    }

    /**
     * @return array{0: Asset, 1: Booking, 2: Booking}
     */
    private function twoApplicantsInContest(): array
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();
        $first = $this->applyAsNewApplicant($asset, 'Peserta Satu', 'satu@example.test');
        $second = $this->applyAsNewApplicant($asset, 'Peserta Dua', 'dua@example.test');

        Carbon::setTestNow($asset->fresh()->booking_deadline_at->copy()->addMinute());
        $this->artisan('bmd:check-booking-deadlines')->assertExitCode(0);

        return [$asset->fresh(), $first->fresh(), $second->fresh()];
    }

    public function test_contest_loser_is_rejected_and_never_enters_the_restriction_list(): void
    {
        [$asset, $winner, $loser] = $this->twoApplicantsInContest();

        $this->editAsAdmin($winner)->callAction('jadwalkan_bc', data: [
            'beauty_contest_scheduled_at' => now()->addWeekdays(2)->setTime(9, 30)->toDateTimeString(),
            'beauty_contest_location' => 'Ruang Rapat UPTD',
            'beauty_contest_notes' => 'Paparan.',
        ])->assertHasNoActionErrors();
        $this->editAsAdmin($winner)->callAction('tetapkan_pemenang_bc', data: [
            'beauty_contest_berita_acara_path' => UploadedFile::fake()->create('berita-acara.pdf', 100, 'application/pdf'),
            'catatan_pemenang' => 'Rencana usaha paling layak.',
        ])->assertHasNoActionErrors();

        $this->assertSame('rejected', $loser->fresh()->status);
        $this->assertSame(0, ApplicantRestriction::count());
        $this->assertSame(1, Booking::where('asset_id', $asset->id)->whereNotIn('status', Booking::CLOSED_STATUSES)->count());
    }

    public function test_admin_can_cancel_the_winner_and_the_asset_is_reopened_with_only_the_winner_restricted(): void
    {
        [$asset, $winner, $loser] = $this->twoApplicantsInContest();

        $this->editAsAdmin($winner)->callAction('jadwalkan_bc', data: [
            'beauty_contest_scheduled_at' => now()->addWeekdays(2)->setTime(9, 30)->toDateTimeString(),
            'beauty_contest_location' => 'Ruang Rapat UPTD',
            'beauty_contest_notes' => 'Paparan.',
        ])->assertHasNoActionErrors();
        $this->editAsAdmin($winner)->callAction('tetapkan_pemenang_bc', data: [
            'beauty_contest_berita_acara_path' => UploadedFile::fake()->create('berita-acara.pdf', 100, 'application/pdf'),
            'catatan_pemenang' => 'Rencana usaha paling layak.',
        ])->assertHasNoActionErrors();

        $this->editAsPetugas($winner)->callAction('batalkan_pengajuan', data: [
            'kategori_alasan' => 'alasan_lain',
            'catatan' => 'Pemenang mengundurkan diri secara lisan.',
        ])->assertHasNoActionErrors();

        $this->assertSame('cancelled', $winner->fresh()->status);
        $this->assertSame('rejected', $loser->fresh()->status);
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
        $this->assertSame(1, ApplicantRestriction::count());
        $this->assertSame($winner->id, ApplicantRestriction::first()->booking_id);
    }

    public function test_cancelling_one_of_two_contest_participants_moves_the_remaining_one_on_without_a_contest(): void
    {
        [$asset, $first, $second] = $this->twoApplicantsInContest();

        $this->editAsPetugas($first)->callAction('batalkan_pengajuan', data: [
            'kategori_alasan' => 'alasan_lain',
            'catatan' => 'Peserta tidak dapat dihubungi.',
        ])->assertHasNoActionErrors();

        $this->assertSame('cancelled', $first->fresh()->status);

        // Peserta yang tersisa otomatis lanjut ke verifikasi berkas tanpa seleksi.
        $remaining = $second->fresh();
        $this->assertSame('document_review', $remaining->status);
        $this->assertSame('none', $remaining->beauty_contest_status);
        $this->assertFalse((bool) $remaining->is_beauty_contest_winner);
        $this->assertSame('proses_booking', $asset->fresh()->status_ketersediaan);
        $this->assertTrue($remaining->statusHistories()->where('to_status', 'document_review')->exists());
    }

    public function test_winner_cannot_be_set_without_the_selection_minutes(): void
    {
        [, $first, $second] = $this->twoApplicantsInContest();

        $this->editAsAdmin($first)->callAction('tetapkan_pemenang_bc', data: [
            'catatan_admin' => 'Tanpa berita acara.',
        ])->assertHasActionErrors(['beauty_contest_berita_acara_path' => 'required']);

        $this->assertSame('beauty_contest', $first->fresh()->status);
        $this->assertSame('beauty_contest', $second->fresh()->status);
    }

    public function test_rejecting_one_of_two_contest_participants_also_moves_the_remaining_one_on(): void
    {
        [, $first, $second] = $this->twoApplicantsInContest();

        $this->assertSame('rejected', $this->changeStatus($first, 'rejected', ['alasan_penolakan' => 'Tidak memenuhi syarat penilaian.']));

        $this->assertSame('document_review', $second->fresh()->status);
        $this->assertSame('none', $second->fresh()->beauty_contest_status);
    }

    public function test_cancelling_one_of_three_contest_participants_keeps_the_other_two_in_the_contest(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();
        $first = $this->applyAsNewApplicant($asset, 'Peserta Satu', 'satu@example.test');
        $second = $this->applyAsNewApplicant($asset, 'Peserta Dua', 'dua@example.test');
        $third = $this->applyAsNewApplicant($asset, 'Peserta Tiga', 'tiga@example.test');

        Carbon::setTestNow($asset->fresh()->booking_deadline_at->copy()->addMinute());
        $this->artisan('bmd:check-booking-deadlines')->assertExitCode(0);
        $this->assertSame('beauty_contest', $third->fresh()->status);

        $this->editAsPetugas($first)->callAction('batalkan_pengajuan', data: [
            'kategori_alasan' => 'alasan_lain',
            'catatan' => 'Peserta tidak dapat dihubungi.',
        ])->assertHasNoActionErrors();

        $this->assertSame('beauty_contest', $second->fresh()->status);
        $this->assertSame('beauty_contest', $third->fresh()->status);
    }

    public function test_applicant_with_incomplete_documents_drops_out_and_the_sole_complete_one_skips_the_contest(): void
    {
        $asset = Asset::where('kode_aset', 'DUMMY-001')->firstOrFail();

        $complete = $this->applyAsNewApplicant($asset, 'Peminat Lengkap', 'lengkap@example.test');
        $incomplete = $this->applyAsNewApplicant($asset, 'Peminat Kurang', 'kurang@example.test');
        $incomplete->documents()->first()->delete();

        Carbon::setTestNow($asset->fresh()->booking_deadline_at->copy()->addMinute());
        $this->artisan('bmd:check-booking-deadlines')->assertExitCode(0);

        $this->assertSame('document_review', $complete->fresh()->status);
        $this->assertSame('expired', $incomplete->fresh()->status);
        $this->assertSame('none', $complete->fresh()->beauty_contest_status);
    }
}
