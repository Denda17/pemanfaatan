<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\SettlesFirstPayment;
use Tests\TestCase;

class BookingPoliciesTest extends TestCase
{
    use DatabaseTransactions;
    use SettlesFirstPayment;

    private User $applicant;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->applicant = User::factory()->create(['role' => 'peminat']);
        $this->booking = $this->makeBooking($this->applicant, 'document_review');
    }

    private function makeBooking(User $owner, string $status): Booking
    {
        return Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'tersedia'])->id,
            'user_id' => $owner->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $owner->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ]);
    }

    private function admin(bool $active = true, bool $kepala = false): User
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => $active]);

        if ($kepala) {
            $admin->makeKepalaUptd();
        }

        return $admin->refresh();
    }

    private function document(string $kode): BookingDocument
    {
        if ($kode === 'REQ_PERJANJIAN_SEWA') {
            $this->settleFirstPayment($this->booking);
        }

        return BookingDocument::create([
            'booking_id' => $this->booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', $kode)->firstOrFail()->id,
            'nomor_dokumen' => $kode.'/X',
            'tanggal_dokumen' => now(),
            'tanggal_perjanjian' => $kode === 'REQ_PERJANJIAN_SEWA' ? now() : null,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'pending',
        ]);
    }

    public function test_booking_view_is_limited_to_active_admin_and_owner(): void
    {
        $this->assertTrue($this->admin()->can('view', $this->booking));
        $this->assertTrue($this->applicant->can('view', $this->booking));
        $this->assertFalse(User::factory()->create(['role' => 'peminat'])->can('view', $this->booking));
        $this->assertFalse($this->admin(active: false)->can('view', $this->booking));
    }

    public function test_applicant_actions_belong_to_the_owner_only_even_for_admins(): void
    {
        // Kode billing baru dapat diminta setelah Keputusan Gubernur disahkan.
        $this->assertFalse($this->applicant->can('requestTerminCode', $this->booking));
        $this->booking->update(['status' => 'approved']);

        foreach (['uploadDocuments', 'requestTerminCode', 'uploadTermin'] as $ability) {
            $this->assertTrue($this->applicant->can($ability, $this->booking), $ability);
            $this->assertFalse($this->admin()->can($ability, $this->booking), $ability);
            $this->assertFalse(User::factory()->create(['role' => 'peminat'])->can($ability, $this->booking), $ability);
        }
    }

    public function test_admin_can_manage_bookings_but_applicant_cannot(): void
    {
        $admin = $this->admin();

        $this->assertTrue($admin->can('viewAny', Booking::class));
        $this->assertTrue($admin->can('update', $this->booking));
        $this->assertFalse($this->applicant->can('viewAny', Booking::class));
        $this->assertFalse($this->applicant->can('update', $this->booking));
        $this->assertFalse($this->admin(active: false)->can('update', $this->booking));
    }

    public function test_only_kepala_uptd_may_delete_bookings_and_documents(): void
    {
        $document = $this->document('REQ_PERJANJIAN_SEWA');
        $kepala = $this->admin(kepala: true);

        $this->assertTrue($kepala->can('delete', $this->booking));
        $this->assertTrue($kepala->can('delete', $document));
        $this->assertTrue($kepala->can('deleteAny', Booking::class));

        foreach ([$this->admin(), $this->applicant] as $user) {
            $this->assertFalse($user->can('delete', $this->booking));
            $this->assertFalse($user->can('delete', $document));
            $this->assertFalse($user->can('deleteAny', Booking::class));
            $this->assertFalse($user->can('deleteAny', BookingDocument::class));
        }
    }

    public function test_pulihkan_permohonan_requires_kepala_and_a_rejected_booking(): void
    {
        $rejected = $this->makeBooking($this->applicant, 'rejected');
        $kepala = $this->admin(kepala: true);

        $this->assertTrue($kepala->can('restoreRejected', $rejected));
        $this->assertFalse($kepala->can('restoreRejected', $this->booking));
        $this->assertFalse($this->admin()->can('restoreRejected', $rejected));
        $this->assertFalse($this->applicant->can('restoreRejected', $rejected));
    }

    public function test_document_view_respects_ownership_and_internal_archives(): void
    {
        $shared = $this->document('REQ_PERJANJIAN_SEWA');
        $internalRequirement = BookingRequirement::all()->first(fn (BookingRequirement $r) => ! $r->isViewableByApplicant());
        $this->assertNotNull($internalRequirement, 'Seeder harus memuat dokumen internal UPTD.');
        $internal = $this->document($internalRequirement->kode);

        $this->assertTrue($this->applicant->can('view', $shared));
        $this->assertTrue($this->applicant->can('download', $shared));
        $this->assertFalse($this->applicant->can('view', $internal));
        $this->assertFalse(User::factory()->create(['role' => 'peminat'])->can('view', $shared));
        $this->assertTrue($this->admin()->can('view', $internal));
        $this->assertFalse($this->admin(active: false)->can('view', $internal));
    }

    public function test_document_create_and_update_are_for_active_admins(): void
    {
        $document = $this->document('REQ_PERJANJIAN_SEWA');

        $this->assertTrue($this->admin()->can('update', $document));
        $this->assertTrue($this->admin()->can('create', BookingDocument::class));
        $this->assertFalse($this->applicant->can('update', $document));
        $this->assertFalse($this->applicant->can('create', BookingDocument::class));
    }

    public function test_restore_action_is_hidden_from_regular_admin_and_shown_to_kepala(): void
    {
        $rejected = $this->makeBooking($this->applicant, 'rejected');

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $rejected->id])
            ->assertActionHidden('pulihkan_permohonan');

        Livewire::actingAs($this->admin(kepala: true))
            ->test(EditBooking::class, ['record' => $rejected->id])
            ->assertActionVisible('pulihkan_permohonan');
    }

    public function test_applicant_cannot_open_another_applicants_booking_status(): void
    {
        $stranger = User::factory()->create(['role' => 'peminat']);

        $this->actingAs($stranger)->get(route('booking.status', $this->booking->kode_booking))->assertForbidden();
        $this->actingAs($this->applicant)->get(route('booking.status', $this->booking->kode_booking))->assertOk();
    }
}
