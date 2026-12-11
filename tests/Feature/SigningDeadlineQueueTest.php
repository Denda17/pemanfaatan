<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Widgets\ActionInboxWidget;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class SigningDeadlineQueueTest extends TestCase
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

    private function booking(string $status = 'approved'): Booking
    {
        return Booking::create([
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
        ]);
    }

    private function kepgub(Booking $booking, string $date, string $verification = 'verified'): void
    {
        BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KEPUTUSAN_GUBERNUR')->firstOrFail()->id,
            'nomor_dokumen' => '032/Kepgub/2026',
            'tanggal_dokumen' => $date,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => $verification,
        ]);
    }

    private function bookingWithKepgub(string $date, string $status = 'approved'): Booking
    {
        $booking = $this->booking($status);
        $this->kepgub($booking, $date);

        return $booking;
    }

    /** @return array{0: array<int, int>, 1: array<int, int>} id lewat batas, id mendekati batas */
    private function scopeIds(): array
    {
        return [
            Booking::signingDeadlineLapsed()->pluck('id')->all(),
            Booking::signingDeadlineApproaching()->pluck('id')->all(),
        ];
    }

    public function test_scopes_match_model_methods_at_boundaries_and_month_ends(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');
        $today = Carbon::today();

        // Batas = hari ini: belum lewat, mendekati. Batas kemarin: lewat. Batas hari ke-14 dan ke-15.
        $cases = [
            'hari_ini' => $today->copy()->subMonthsNoOverflow(3)->toDateString(),
            'kemarin' => $today->copy()->subDay()->subMonthsNoOverflow(3)->toDateString(),
            'h14' => '2026-09-25',
            'h15' => '2026-09-26',
            'jauh' => '2026-12-01',
            'akhir_bulan_30_agu' => '2026-08-30',
            'akhir_bulan_31_agu' => '2026-08-31',
            'akhir_bulan_28_nov' => '2026-08-28',
            'akhir_bulan_31_mei' => '2026-05-31',
            'akhir_bulan_30_nov_ke_feb' => '2026-11-30',
            'akhir_bulan_28_feb' => '2026-11-28',
            'lewat_lama' => '2025-01-15',
        ];

        $ids = [];
        foreach ($cases as $name => $date) {
            $ids[$name] = $this->bookingWithKepgub($date)->id;
        }

        // Uji pada beberapa "hari ini" supaya batas akhir bulan tersentuh dari dua sisi.
        foreach (['2026-12-11', '2026-11-29', '2026-11-30', '2026-12-01', '2027-02-27', '2027-02-28', '2027-03-01'] as $now) {
            Carbon::setTestNow("{$now} 10:00:00");
            [$lapsed, $approaching] = $this->scopeIds();

            foreach ($ids as $name => $id) {
                $booking = Booking::find($id);
                $deadline = $booking->signingDeadline();
                $daysLeft = (int) now()->startOfDay()->diffInDays($deadline->copy()->startOfDay(), false);

                $this->assertSame($booking->isSigningDeadlineLapsed(), in_array($id, $lapsed, true), "lapsed {$name} @ {$now}");
                $this->assertSame(
                    ! $booking->isSigningDeadlineLapsed() && $daysLeft <= Booking::SIGNING_WARNING_DAYS,
                    in_array($id, $approaching, true),
                    "approaching {$name} @ {$now}"
                );
            }
        }

        Carbon::setTestNow('2026-12-11 10:00:00');
        [$lapsed, $approaching] = $this->scopeIds();
        $this->assertContains($ids['kemarin'], $lapsed);
        $this->assertNotContains($ids['hari_ini'], $lapsed);
        $this->assertContains($ids['hari_ini'], $approaching);
        $this->assertContains($ids['h14'], $approaching);
        $this->assertNotContains($ids['h15'], $approaching);
        $this->assertNotContains($ids['h15'], $lapsed);
    }

    public function test_scopes_follow_the_same_kepgub_selection_as_the_model(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');

        // Dua Kepgub terverifikasi: yang tanggalnya terbaru dipakai (lama sudah lewat, baru belum).
        $booking = $this->bookingWithKepgub('2026-01-10');
        $this->kepgub($booking, '2026-11-20');

        // Terverifikasi didahulukan atas yang pending meski pending lebih baru.
        $verifiedFirst = $this->bookingWithKepgub('2026-02-01');
        $this->kepgub($verifiedFirst, '2026-11-25', 'pending');

        [$lapsed, $approaching] = $this->scopeIds();

        $this->assertNotContains($booking->id, $lapsed);
        $this->assertFalse($booking->isSigningDeadlineLapsed());
        $this->assertSame('2027-02-20', $booking->signingDeadline()->toDateString());

        $this->assertSame($verifiedFirst->isSigningDeadlineLapsed(), in_array($verifiedFirst->id, $lapsed, true));
        $this->assertContains($verifiedFirst->id, $lapsed);
        $this->assertNotContains($verifiedFirst->id, $approaching);
    }

    public function test_closed_signed_and_kepgub_less_bookings_are_excluded(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');

        $included = $this->bookingWithKepgub('2026-01-01');
        $approaching = $this->bookingWithKepgub('2026-09-15');
        $excluded = [$this->booking('approved')];

        foreach (['contract_signed', 'rejected', 'expired', 'cancelled'] as $status) {
            $excluded[] = $this->bookingWithKepgub('2026-01-01', $status);
            $excluded[] = $this->bookingWithKepgub('2026-09-15', $status);
        }

        [$lapsedIds, $approachingIds] = $this->scopeIds();

        $this->assertContains($included->id, $lapsedIds);
        $this->assertContains($approaching->id, $approachingIds);

        foreach ($excluded as $booking) {
            $this->assertNotContains($booking->id, $lapsedIds);
            $this->assertNotContains($booking->id, $approachingIds);
        }
    }

    public function test_list_tabs_show_correct_badges_and_records(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $lapsed = $this->bookingWithKepgub('2026-01-01');
        $approaching = $this->bookingWithKepgub('2026-09-15');
        $fine = $this->bookingWithKepgub('2026-12-01');
        $baselineLapsed = Booking::signingDeadlineLapsed()->count();
        $baselineApproaching = Booking::signingDeadlineApproaching()->count();

        $component = Livewire::actingAs($admin)->test(ListBookings::class);
        $tabs = $component->instance()->getTabs();

        $this->assertSame($baselineLapsed, $tabs['lewat_batas']->getBadge());
        $this->assertSame($baselineApproaching, $tabs['mendekati_batas']->getBadge());
        $this->assertSame('danger', $tabs['lewat_batas']->getBadgeColor());
        $this->assertSame('warning', $tabs['mendekati_batas']->getBadgeColor());

        Livewire::actingAs($admin)->test(ListBookings::class, ['activeTab' => 'lewat_batas'])
            ->assertCanSeeTableRecords([$lapsed])
            ->assertCanNotSeeTableRecords([$approaching, $fine]);

        Livewire::actingAs($admin)->test(ListBookings::class, ['activeTab' => 'mendekati_batas'])
            ->assertCanSeeTableRecords([$approaching])
            ->assertCanNotSeeTableRecords([$lapsed, $fine]);
    }

    public function test_widget_shows_both_items_with_counts_and_links(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->bookingWithKepgub('2026-01-01');
        $this->bookingWithKepgub('2026-01-02');
        $this->bookingWithKepgub('2026-09-15');

        $lapsed = Booking::signingDeadlineLapsed()->count();
        $approaching = Booking::signingDeadlineApproaching()->count();

        $html = Livewire::actingAs($admin)->test(ActionInboxWidget::class)
            ->assertSee('Melewati batas 3 bulan penandatanganan')
            ->assertSee('Mendekati batas 3 bulan')
            ->assertSee('activeTab=lewat_batas', false)
            ->assertSee('activeTab=mendekati_batas', false)
            ->html();

        $this->assertGreaterThanOrEqual(2, $lapsed);
        $this->assertGreaterThanOrEqual(1, $approaching);
        $this->assertMatchesRegularExpression('/Melewati batas 3 bulan penandatanganan.*?'.$lapsed.'/s', $html);
    }

    public function test_widget_hides_items_when_zero(): void
    {
        Carbon::setTestNow('2026-12-11 10:00:00');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->bookingWithKepgub('2026-12-01');

        if (Booking::signingDeadlineLapsed()->exists() || Booking::signingDeadlineApproaching()->exists()) {
            $this->markTestSkipped('Database uji berisi booking lain yang melewati/mendekati batas.');
        }

        Livewire::actingAs($admin)->test(ActionInboxWidget::class)
            ->assertDontSee('Melewati batas 3 bulan penandatanganan')
            ->assertDontSee('Mendekati batas 3 bulan');
    }
}
