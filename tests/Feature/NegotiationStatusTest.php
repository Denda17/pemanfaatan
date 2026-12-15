<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use App\Services\BookingCancellationService;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

/**
 * Status baru "negotiation" (Negosiasi) di antara field_survey dan governor_approval.
 */
class NegotiationStatusTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_kepala_uptd' => false]);
    }

    private function booking(string $status, ?Asset $asset = null): Booking
    {
        return Booking::create([
            'asset_id' => ($asset ?? Asset::factory()->create(['status_ketersediaan' => 'proses_booking']))->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ] + $this->identityFields());
    }

    private function changeStatus(Booking $booking, string $status): string
    {
        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => $status])
            ->call('save');

        return $booking->fresh()->status;
    }

    public function test_field_survey_cannot_jump_to_governor_approval_but_goes_through_negotiation(): void
    {
        $booking = $this->booking('field_survey');

        $this->assertFalse($booking->canAdminTransitionTo('governor_approval'));
        $this->assertTrue($booking->canAdminTransitionTo('negotiation'));

        $this->assertSame('field_survey', $this->changeStatus($booking, 'governor_approval'), 'lewat form admin');

        $this->assertSame('negotiation', $this->changeStatus($booking, 'negotiation'));
        $this->assertTrue($booking->fresh()->canAdminTransitionTo('governor_approval'));
        $this->assertTrue($booking->fresh()->canAdminTransitionTo('field_survey'));
        $this->assertSame('governor_approval', $this->changeStatus($booking, 'governor_approval'));

        $this->assertTrue($booking->fresh()->canAdminTransitionTo('negotiation'), 'mundur dari persetujuan gubernur');
        $this->assertSame('negotiation', $this->changeStatus($booking, 'negotiation'));
    }

    public function test_admin_form_offers_negotiation_option_at_field_survey(): void
    {
        $booking = $this->booking('field_survey');

        Livewire::actingAs($this->admin())
            ->test(EditBooking::class, ['record' => $booking->id])
            ->assertFormFieldExists('status', function (Select $field): bool {
                $options = $field->getOptions();

                return ($options['negotiation'] ?? null) === 'Negosiasi'
                    && ! array_key_exists('governor_approval', $options);
            });
    }

    public function test_applicant_status_page_shows_seven_steps_with_negotiation_active(): void
    {
        $booking = $this->booking('negotiation');

        $steps = $booking->timelineSteps();
        $this->assertCount(7, $steps);
        $this->assertSame(4, $booking->status_step);
        $this->assertSame('Negosiasi', $steps[3]['title']);
        $this->assertSame([1, 2, 3], array_column(array_filter($steps, fn ($s) => $s['completed']), 'step'));
        $this->assertSame([4], array_values(array_column(array_filter($steps, fn ($s) => $s['active']), 'step')));

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('dari 7')
            ->assertDontSee('dari 6')
            ->assertSee('Negosiasi')
            ->assertSee('data-step-targets="requirement-REQ_BA_NEGOSIASI,berkas-persyaratan"', false);
    }

    public function test_status_page_after_document_stage_has_no_verification_banner_and_uses_indonesian_months(): void
    {
        $booking = $this->booking('contract_signed');
        $booking->update(['tanggal_booking' => Carbon::create(2026, 12, 3, 9, 30)]);

        $this->actingAs($this->applicant)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertDontSee('Seluruh Berkas Telah Berhasil Dikirimkan')
            ->assertSee('03 Desember 2026')
            ->assertDontSee('December');
    }

    public function test_negotiation_booking_can_be_cancelled_without_first_deposit(): void
    {
        $booking = $this->booking('negotiation');
        $admin = $this->admin();
        $service = app(BookingCancellationService::class);

        $this->assertNull($service->blockReason($booking, $admin));

        $service->cancel($booking, $admin, 'alasan_lain', 'Peminat mundur saat negosiasi.');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame('negotiation', $booking->statusHistories()->first()->from_status);
    }

    public function test_window_gate_blocks_jump_from_document_review_to_negotiation_until_window_ends(): void
    {
        $deadline = now()->addDays(2)->setTime(23, 59, 59);
        $asset = Asset::factory()->create([
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => $deadline->copy()->subDays(7),
            'booking_deadline_at' => $deadline,
        ]);
        $booking = $this->booking('document_review', $asset);
        foreach (BookingRequirement::whereIn('kode', $booking->getRequiredRequirementCodes())->get() as $req) {
            BookingDocument::create([
                'booking_id' => $booking->id,
                'booking_requirement_id' => $req->id,
                'file_path' => 'dokumen_'.$req->kode.'.pdf',
                'status_verifikasi' => 'pending',
            ]);
        }

        try {
            $booking->update(['status' => 'negotiation']);
            $this->fail('Perpindahan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('jendela 5 hari kerja', $e->errors()['status'][0]);
        }
        $this->assertSame('document_review', $booking->fresh()->status);

        Carbon::setTestNow($deadline->copy()->addMinute());
        $booking->fresh()->update(['status' => 'negotiation']);
        $this->assertSame('negotiation', $booking->fresh()->status);
    }

    public function test_status_change_email_for_negotiation_mentions_negotiation(): void
    {
        $booking = $this->booking('field_survey');
        $booking->update(['status' => 'negotiation']);

        Notification::assertSentOnDemand(BookingStatusChangedNotification::class, function ($n): bool {
            $text = implode(' ', unserialize(serialize($n))->toMail(new \stdClass)->introLines);

            return str_contains($text, 'tahap Negosiasi') && str_contains($text, 'besaran sewa');
        });
    }
}
