<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use App\Notifications\BookingStatusChangedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class BookingConcurrencySafetyTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Booking::flushEventListeners();
        Booking::clearBootedModels();

        parent::tearDown();
    }

    private function makeAsset(): Asset
    {
        return Asset::create([
            'nama_objek' => 'Aset Uji '.uniqid(),
            'kode_aset' => 'AST-'.uniqid(),
            'bentuk_objek' => 'Tanah',
            'status_pengelola' => 'BPKAD Jabar',
            'kabupaten_kota' => 'Kota Bandung',
            'alamat' => 'Jl. Uji No. 1',
            'luas_tanah' => 500,
            'status_ketersediaan' => 'tersedia',
            'estimasi_tarif_tahunan' => 25000000,
        ]);
    }

    private function bookingAttributes(Asset $asset, User $user, array $overrides = []): array
    {
        return array_merge([
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081111',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'bertahap',
            'status' => 'pending',
            'tanggal_booking' => now(),
        ], $overrides);
    }

    private function formData(array $overrides = []): array
    {
        return array_merge([
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Pemohon Uji',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Usaha kuliner',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
        ], $overrides);
    }

    public function test_booking_code_collision_is_retried_with_a_new_code(): void
    {
        $asset = $this->makeAsset();
        $first = Booking::create($this->bookingAttributes($asset, User::factory()->create()));

        $forcedCollisions = 0;
        Booking::creating(function (Booking $booking) use ($first, &$forcedCollisions) {
            if ($forcedCollisions === 0) {
                $forcedCollisions++;
                $booking->kode_booking = $first->kode_booking;
            }
        });

        $second = Booking::createWithUniqueCode($this->bookingAttributes($asset, User::factory()->create()));

        $this->assertSame(1, $forcedCollisions);
        $this->assertNotSame($first->kode_booking, $second->kode_booking);
        $this->assertSame(2, Booking::where('asset_id', $asset->id)->count());
    }

    public function test_store_creates_one_booking_and_starts_deadline(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);

        $this->actingAs($user)->post(route('booking.store', $asset->slug), $this->formData())
            ->assertSessionHas('success');

        $this->assertSame(1, Booking::where('asset_id', $asset->id)->count());
        $asset->refresh();
        $this->assertSame('proses_booking', $asset->status_ketersediaan);
        $this->assertNotNull($asset->booking_deadline_at);
    }

    public function test_second_submission_by_same_user_is_rejected_by_locked_recheck(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);

        $this->actingAs($user)->post(route('booking.store', $asset->slug), $this->formData());
        $this->actingAs($user)->post(route('booking.store', $asset->slug), $this->formData())
            ->assertSessionHas('error');

        $this->assertSame(1, Booking::where('asset_id', $asset->id)->where('user_id', $user->id)->count());
    }

    public function test_failed_transaction_rolls_back_and_removes_uploaded_proposal(): void
    {
        Storage::fake('local');
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);

        Booking::creating(function () {
            throw new \RuntimeException('gagal sengaja');
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($user)->post(route('booking.store', $asset->slug), $this->formData([
                'durasi_sewa_tahun' => 6,
                'proposal_bisnis' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
            ]));
            $this->fail('Pengecualian seharusnya diteruskan.');
        } catch (\RuntimeException $e) {
            $this->assertSame('gagal sengaja', $e->getMessage());
        }

        $this->assertSame(0, Booking::where('asset_id', $asset->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('booking-documents'));
        $asset->refresh();
        $this->assertSame('tersedia', $asset->status_ketersediaan);
        $this->assertNull($asset->booking_deadline_at);
    }

    public function test_deadline_evaluation_is_idempotent_and_sends_no_duplicate_notifications(): void
    {
        Carbon::setTestNow('2026-11-16 10:00:00');
        $asset = $this->makeAsset();
        $booking = Booking::create($this->bookingAttributes($asset, User::factory()->create(), ['email' => 'a@example.test']));
        $asset->update([
            'status_ketersediaan' => 'proses_booking',
            'booking_opened_at' => now(),
            'booking_deadline_at' => now()->addDay(),
        ]);

        Carbon::setTestNow('2026-11-20 10:00:00');
        Notification::fake();

        Booking::evaluateDeadlineForAsset($asset->fresh());
        $this->assertSame('expired', $booking->fresh()->status);
        Notification::assertSentOnDemandTimes(BookingStatusChangedNotification::class, 1);

        Booking::evaluateDeadlineForAsset($asset->fresh());
        Notification::assertSentOnDemandTimes(BookingStatusChangedNotification::class, 1);
        $this->assertSame('tersedia', $asset->fresh()->status_ketersediaan);
    }

    public function test_termin_code_request_twice_keeps_single_payment_row(): void
    {
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);
        $booking = Booking::create($this->bookingAttributes($asset, $user, ['durasi_sewa_tahun' => 3, 'skema_pembayaran' => 'bertahap', 'status' => 'contract_signed']));

        $this->actingAs($user)->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 2]);
        $this->actingAs($user)->post(route('booking.request-termin-code', $booking->kode_booking), ['termin_ke' => 2]);

        $this->assertSame(1, BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 2)->count());
    }

    public function test_paid_termin_cannot_be_overwritten_by_new_upload(): void
    {
        Storage::fake('local');
        Notification::fake();
        $asset = $this->makeAsset();
        $user = User::factory()->create(['role' => 'peminat']);
        $booking = Booking::create($this->bookingAttributes($asset, $user, ['durasi_sewa_tahun' => 3]));
        BookingPayment::create([
            'booking_id' => $booking->id,
            'termin_ke' => 2,
            'tahun_ke' => 'Tahun ke-2',
            'status_pembayaran' => 'lunas',
        ]);

        $this->actingAs($user)->post(route('booking.upload-termin', $booking->kode_booking), [
            'termin_ke' => 2,
            'bukti_file' => UploadedFile::fake()->create('bukti.pdf', 50, 'application/pdf'),
        ])->assertSessionHas('error');

        $this->assertSame('lunas', BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 2)->value('status_pembayaran'));
    }
}
