<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Gerbang keterbukaan: pengajuan tidak boleh dimajukan dari tinjauan berkas ke survei (atau lompatan setelahnya)
 * sebelum jendela 5 hari kerja objek berakhir, termasuk bagi peminat tunggal.
 */
class BookingWindowGateTest extends TestCase
{
    use DatabaseTransactions;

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

    private function makeAsset(?Carbon $deadline): Asset
    {
        return Asset::create([
            'kode_aset' => 'AST-GATE-'.uniqid(),
            'nama_objek' => 'Objek Gerbang Jendela',
            'bentuk_objek' => 'Tanah',
            'kabupaten_kota' => 'Kota Bandung',
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => $deadline ? $deadline->copy()->subDays(7) : null,
            'booking_deadline_at' => $deadline,
        ]);
    }

    private function makeBooking(Asset $asset, string $status = 'document_review', bool $complete = true): Booking
    {
        $booking = Booking::create([
            'kode_booking' => 'BKG-GATE-'.uniqid(),
            'asset_id' => $asset->id,
            'user_id' => User::factory()->create()->id,
            'nama_pemohon' => 'Peminat '.uniqid(),
            'nomor_whatsapp' => '08'.random_int(100000000, 999999999),
            'status' => $status,
        ]);

        if ($complete) {
            foreach (BookingRequirement::whereIn('kode', $booking->getRequiredRequirementCodes())->get() as $req) {
                BookingDocument::create([
                    'booking_id' => $booking->id,
                    'booking_requirement_id' => $req->id,
                    'file_path' => 'dokumen_'.$req->kode.'.pdf',
                    'status_verifikasi' => 'pending',
                ]);
            }
        }

        return $booking;
    }

    public function test_sole_applicant_cannot_advance_to_survey_before_window_ends(): void
    {
        $deadline = now()->addDays(2)->setTime(23, 59, 59);
        $booking = $this->makeBooking($this->makeAsset($deadline));

        try {
            $booking->update(['status' => 'field_survey']);
            $this->fail('Perpindahan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $message = $e->errors()['status'][0];
            $this->assertStringContainsString('jendela 5 hari kerja', $message);
            $this->assertStringContainsString($deadline->format('H:i'), $message);
            $this->assertStringContainsString($deadline->format('d'), $message);
        }

        $this->assertSame('document_review', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->transitionBlockReason('field_survey'));
    }

    public function test_sole_applicant_can_advance_after_window_ends(): void
    {
        $asset = $this->makeAsset(now()->addDays(2));
        $booking = $this->makeBooking($asset);

        Carbon::setTestNow(now()->addDays(3));

        $booking = $booking->fresh();
        $this->assertNull($booking->transitionBlockReason('field_survey'));
        $booking->update(['status' => 'field_survey']);

        $this->assertSame('field_survey', $booking->fresh()->status);
    }

    public function test_lapsed_window_without_automatic_check_sends_both_complete_applicants_to_contest(): void
    {
        $asset = $this->makeAsset(now()->addDays(2));
        $first = $this->makeBooking($asset);
        $second = $this->makeBooking($asset);

        Carbon::setTestNow(now()->addDays(3));

        try {
            $first->fresh()->update(['status' => 'field_survey']);
            $this->fail('Perpindahan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('beauty contest', $e->errors()['status'][0]);
        }

        $this->assertSame('beauty_contest', $first->fresh()->status);
        $this->assertSame('beauty_contest', $second->fresh()->status);
    }

    public function test_lapsed_window_expires_incomplete_applicant_and_rejects_advance(): void
    {
        $asset = $this->makeAsset(now()->addDays(2));
        $incomplete = $this->makeBooking($asset, 'document_review', false);

        Carbon::setTestNow(now()->addDays(3));

        try {
            $incomplete->fresh()->update(['status' => 'field_survey']);
            $this->fail('Perpindahan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('kedaluwarsa', $e->errors()['status'][0]);
        }

        $this->assertSame('expired', $incomplete->fresh()->status);
    }

    public function test_beauty_contest_winner_is_not_gated(): void
    {
        $asset = $this->makeAsset(now()->addDays(2));
        $winner = $this->makeBooking($asset);
        $winner->update(['is_beauty_contest_winner' => true, 'beauty_contest_status' => 'completed']);

        $winner->update(['status' => 'field_survey']);

        $this->assertSame('field_survey', $winner->fresh()->status);
    }

    public function test_object_without_deadline_is_not_gated(): void
    {
        $booking = $this->makeBooking($this->makeAsset(null));

        $booking->update(['status' => 'field_survey']);

        $this->assertSame('field_survey', $booking->fresh()->status);
    }

    public function test_jump_to_governor_approval_is_also_rejected_by_model(): void
    {
        $booking = $this->makeBooking($this->makeAsset(now()->addDays(2)));

        $this->expectException(ValidationException::class);

        try {
            $booking->update(['status' => 'governor_approval']);
        } finally {
            $this->assertSame('document_review', $booking->fresh()->status);
        }
    }

    public function test_rejection_and_expiry_before_deadline_remain_possible(): void
    {
        $asset = $this->makeAsset(now()->addDays(2));
        $rejected = $this->makeBooking($asset);
        $expired = $this->makeBooking($asset);

        $this->assertNull($rejected->transitionBlockReason('rejected'));
        $rejected->update(['status' => 'rejected', 'alasan_penolakan' => 'Tidak memenuhi syarat.']);
        $expired->update(['status' => 'expired', 'alasan_penolakan' => 'Tidak ada tindak lanjut.']);

        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
    }

    public function test_cancellation_before_deadline_remains_possible(): void
    {
        $booking = $this->makeBooking($this->makeAsset(now()->addDays(2)));

        $booking->update(['status' => 'cancelled']);

        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_moving_back_from_survey_to_document_review_is_not_gated(): void
    {
        $booking = $this->makeBooking($this->makeAsset(now()->addDays(2)), 'field_survey');

        $booking->update(['status' => 'document_review']);

        $this->assertSame('document_review', $booking->fresh()->status);
    }
}
