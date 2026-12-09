<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingStatusHistory;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class BookingRestoreAndHistoryTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeAsset(array $overrides = []): Asset
    {
        return Asset::factory()->create(array_merge(['status_ketersediaan' => 'tersedia'], $overrides));
    }

    private function makeBooking(Asset $asset, string $status, array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'asset_id' => $asset->id,
            'user_id' => User::factory()->create(['role' => 'peminat'])->id,
            'nama_pemohon' => 'Pemohon Uji',
            'email' => 'uji.'.uniqid().'@example.test',
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => $status,
            'tanggal_booking' => now(),
        ], $overrides));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function kepala(): User
    {
        $kepala = $this->admin();
        $kepala->makeKepalaUptd();

        return $kepala->fresh();
    }

    public function test_rejected_booking_can_be_restored_with_history_and_fresh_deadline(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-11-16 10:00:00');
        $asset = $this->makeAsset();
        $booking = $this->makeBooking($asset, 'rejected');
        $asset->refresh();
        $this->assertSame('tersedia', $asset->status_ketersediaan);

        $admin = $this->kepala();
        $this->actingAs($admin);
        Carbon::setTestNow('2026-11-18 10:00:00');

        $booking->restoreFromRejection($admin, 'Salah tolak, berkas ternyata lengkap.');

        $booking->refresh();
        $asset->refresh();
        $this->assertSame('document_review', $booking->status);
        $this->assertNull($booking->alasan_penolakan);
        $this->assertSame('proses_booking', $asset->status_ketersediaan);
        $this->assertTrue($asset->booking_deadline_at->gt(now()));

        $history = BookingStatusHistory::where('booking_id', $booking->id)->latest('id')->first();
        $this->assertSame('rejected', $history->from_status);
        $this->assertSame('document_review', $history->to_status);
        $this->assertSame($admin->id, $history->user_id);
        $this->assertSame('petugas', $history->source);
        $this->assertSame('Salah tolak, berkas ternyata lengkap.', $history->reason);

        Notification::assertSentOnDemand(BookingStatusChangedNotification::class);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonRestorableStatuses(): array
    {
        return [
            'expired' => ['expired'],
            'cancelled' => ['cancelled'],
            'contract_signed' => ['contract_signed'],
            'pending' => ['pending'],
        ];
    }

    #[DataProvider('nonRestorableStatuses')]
    public function test_only_rejected_status_is_restorable(string $status): void
    {
        Notification::fake();
        $booking = $this->makeBooking($this->makeAsset(), $status);

        $this->expectException(\DomainException::class);
        $booking->restoreFromRejection($this->kepala(), 'Uji pemulihan status lain.');
    }

    public function test_beauty_contest_loser_cannot_be_restored(): void
    {
        Notification::fake();
        $booking = $this->makeBooking($this->makeAsset(), 'rejected', [
            'beauty_contest_status' => 'completed',
            'is_beauty_contest_winner' => false,
        ]);

        $this->assertStringContainsString('beauty contest', (string) $booking->restoreBlockReason());
    }

    public function test_restore_is_blocked_when_another_applicant_is_already_in_selection_or_awarded(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $rejected = $this->makeBooking($asset, 'rejected');
        $other = $this->makeBooking($asset, 'beauty_contest');

        $this->assertNotNull($rejected->restoreBlockReason());

        $other->update(['status' => 'document_review', 'is_beauty_contest_winner' => true]);
        $this->assertNotNull($rejected->fresh()->restoreBlockReason());
    }

    public function test_restore_is_blocked_when_asset_is_rented_or_window_closed(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-11-16 10:00:00');

        $rented = $this->makeAsset(['status_ketersediaan' => 'tersewa']);
        $this->assertNotNull($this->makeBooking($rented, 'rejected')->restoreBlockReason());

        $closed = $this->makeAsset();
        $closed->update([
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => now()->subDays(10),
            'booking_deadline_at' => now()->subDay(),
        ]);
        $this->assertNotNull($this->makeBooking($closed, 'rejected')->restoreBlockReason());
    }

    public function test_restore_is_blocked_when_applicant_has_another_active_booking_on_same_asset(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);
        $rejected = $this->makeBooking($asset, 'rejected', ['user_id' => $user->id]);
        $this->makeBooking($asset, 'pending', ['user_id' => $user->id]);

        $this->assertStringContainsString('pengajuan aktif', (string) $rejected->fresh()->restoreBlockReason());
    }

    public function test_restore_action_is_visible_only_for_rejected_and_requires_reason(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $rejected = $this->makeBooking($asset, 'rejected');
        $pending = $this->makeBooking($this->makeAsset(), 'pending');
        $admin = $this->kepala();

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $pending->id])
            ->assertActionHidden('pulihkan_permohonan');

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $rejected->id])
            ->assertActionVisible('pulihkan_permohonan')
            ->callAction('pulihkan_permohonan', ['alasan_pemulihan' => 'pendek'])
            ->assertHasActionErrors(['alasan_pemulihan']);

        $this->assertSame('rejected', $rejected->fresh()->status);

        Livewire::actingAs($admin)->test(EditBooking::class, ['record' => $rejected->id])
            ->callAction('pulihkan_permohonan', ['alasan_pemulihan' => 'Penolakan keliru, berkas lengkap.'])
            ->assertHasNoActionErrors();

        $this->assertSame('document_review', $rejected->fresh()->status);
    }

    public function test_status_history_records_creation_system_and_admin_changes(): void
    {
        Notification::fake();
        $booking = $this->makeBooking($this->makeAsset(), 'pending');

        $booking->update(['status' => 'expired']);
        $this->actingAs($this->admin());
        $booking->update(['status' => 'rejected']);

        $rows = BookingStatusHistory::where('booking_id', $booking->id)->orderBy('id')->get();
        $this->assertSame([null, 'pending'], [$rows[0]->from_status, $rows[0]->to_status]);
        $this->assertSame('sistem', $rows[1]->source);
        $this->assertSame('petugas', $rows[2]->source);
        $this->assertCount(3, $rows);

        $booking->update(['catatan_admin' => 'tanpa perubahan status']);
        $this->assertCount(3, BookingStatusHistory::where('booking_id', $booking->id)->get());
    }

    public function test_expired_and_cancelled_applicants_can_apply_again_but_active_ones_cannot(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);
        $this->makeBooking($asset, 'expired', ['user_id' => $user->id, 'email' => $user->email]);

        $form = [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Pemohon Ulang',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
        ];

        $this->actingAs($user)->post(route('booking.store', $asset->slug), $form)->assertSessionHas('success');
        $this->actingAs($user)->post(route('booking.store', $asset->slug), $form)->assertSessionHas('error');
        $this->assertSame(1, Booking::where('asset_id', $asset->id)->where('user_id', $user->id)->where('status', 'pending')->count());
    }
}
