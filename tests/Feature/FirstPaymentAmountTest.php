<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\BookingResource\RelationManagers\TerminPaymentsRelationManager;
use App\Models\Asset;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\ProvidesSkpdData;
use Tests\TestCase;

/**
 * Nominal pembayaran pertama: ditetapkan petugas (nilai sewa × faktor), terlihat oleh penyewa,
 * dan dicocokkan dengan setoran saat disahkan.
 */
class FirstPaymentAmountTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesSkpdData;

    private User $admin;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->applicant = User::factory()->create(['role' => 'peminat']);
    }

    private function booking(string $scheme, int $years = 3, ?float $rate = null): Booking
    {
        return Booking::createWithUniqueCode([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'proses_booking'])->id,
            'user_id' => $this->applicant->id,
            'nama_pemohon' => 'Pemohon Nominal',
            'email' => $this->applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => $years,
            'skema_pembayaran' => $scheme,
            'nilai_sewa_tahunan' => $rate,
            'status' => 'approved',
            'tanggal_booking' => now()->subDays(5),
        ]);
    }

    /**
     * Unggah bukti setor lewat rute termin; kode billing (diterbitkan admin) disiapkan dulu bila diminta.
     */
    private function upload(Booking $booking, bool $withCode = true): TestResponse
    {
        if ($withCode) {
            BookingPayment::firstOrCreate(
                ['booking_id' => $booking->id, 'termin_ke' => 1],
                ['tahun_ke' => 'Tahun ke-1', 'kode_pembayaran' => 'BILL-0001', 'status_pembayaran' => 'kode_terbit'],
            );
        }

        return $this->actingAs($this->applicant)->post(route('booking.upload-termin', $booking->kode_booking), [
            'termin_ke' => 1,
            'bukti_file' => UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf'),
        ]);
    }

    public function test_the_expected_first_payment_is_termin_one_for_installments_and_the_total_for_a_lump_sum(): void
    {
        $this->assertNull($this->booking('bertahap')->expectedFirstPayment());
        $this->assertSame(125000000.0, $this->booking('bertahap', 3, 100000000)->expectedFirstPayment());
        $this->assertSame(300000000.0, $this->booking('sekaligus', 3, 100000000)->expectedFirstPayment());
    }

    public function test_the_applicant_cannot_upload_payment_proof_before_the_value_is_set(): void
    {
        foreach (['sekaligus', 'bertahap'] as $scheme) {
            $booking = $this->booking($scheme);

            $this->upload($booking, withCode: false)->assertSessionHas('error');
            $this->assertSame(0, $booking->payments()->count());

            // Bahkan dengan kode terbit, nominal yang belum ditetapkan menahan unggahan bukti setor.
            $this->upload($booking)->assertSessionHas('error');
            $this->assertNull($booking->payments()->first()->file_path);
            $booking->payments()->delete();

            $this->actingAs($this->applicant)->get(route('booking.status', $booking->kode_booking))
                ->assertOk()->assertSee('Nominal pembayaran belum ditetapkan petugas');
        }
    }

    public function test_the_termin_upload_route_is_gated_for_termin_one_too(): void
    {
        $booking = $this->booking('bertahap');

        $this->actingAs($this->applicant)->post(route('booking.upload-termin', $booking->kode_booking), [
            'termin_ke' => 1,
            'bukti_file' => UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf'),
        ])->assertSessionHas('error');

        $this->assertSame(0, $booking->payments()->count());
    }

    public function test_termin_one_gets_its_nominal_on_upload_and_follows_a_later_value_change_until_paid(): void
    {
        $booking = $this->booking('bertahap', 3, 100000000);

        $this->upload($booking)->assertSessionHasNoErrors();
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();
        $this->assertEquals(125000000, $payment->nominal_kewajiban);

        $booking->update(['nilai_sewa_tahunan' => 120000000]);
        $this->assertEquals(150000000, $payment->fresh()->nominal_kewajiban);

        $payment->update(['status_pembayaran' => 'lunas']);
        $booking->update(['nilai_sewa_tahunan' => 90000000]);
        $this->assertEquals(150000000, $payment->fresh()->nominal_kewajiban, 'termin lunas tidak diubah');
    }

    public function test_the_status_page_shows_the_amount_to_pay(): void
    {
        $installment = $this->booking('bertahap', 3, 100000000);
        $lumpSum = $this->booking('sekaligus', 3, 100000000);

        $this->actingAs($this->applicant)->get(route('booking.status', $installment->kode_booking))
            ->assertOk()->assertSee('Nominal yang harus disetor: Rp 125.000.000')->assertSee('125%');
        $this->actingAs($this->applicant)->get(route('booking.status', $lumpSum->kode_booking))
            ->assertOk()->assertSee('Nominal yang harus disetor: Rp 300.000.000');
    }

    public function test_settling_termin_one_records_the_deposit_and_requires_a_note_on_a_mismatch(): void
    {
        $booking = $this->booking('bertahap', 3, 100000000);
        $this->upload($booking)->assertSessionHasNoErrors();
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();

        $manager = fn () => Livewire::actingAs($this->admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class]);

        $manager()->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 100000000])
            ->assertHasTableActionErrors(['catatan_selisih' => 'required']);
        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);

        $manager()->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 100000000, 'catatan_selisih' => 'Kurang 25 jt, dilunasi bersama Termin 2.'])
            ->assertHasNoTableActionErrors();

        $payment->refresh();
        $this->assertSame('lunas', $payment->status_pembayaran);
        $this->assertEquals(100000000, $payment->nominal_disetor);
        $this->assertStringContainsString('Kurang 25 jt', (string) $payment->catatan);
    }

    public function test_a_matching_deposit_needs_no_note(): void
    {
        $booking = $this->booking('bertahap', 3, 100000000);
        $this->upload($booking)->assertSessionHasNoErrors();
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 125000000])
            ->assertHasNoTableActionErrors();

        $this->assertSame('lunas', $payment->fresh()->status_pembayaran);
        $this->assertNull($payment->fresh()->catatan);
    }

    public function test_settling_a_lump_sum_payment_records_the_deposit_on_the_booking(): void
    {
        $booking = $this->booking('sekaligus', 3, 100000000);
        $this->upload($booking)->assertSessionHasNoErrors();
        $payment = BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->firstOrFail();
        $this->assertEquals(300000000, $payment->nominal_kewajiban);

        $manager = fn () => Livewire::actingAs($this->admin)
            ->test(TerminPaymentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class]);

        $manager()->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 290000000])
            ->assertHasTableActionErrors(['catatan_selisih' => 'required']);
        $this->assertSame('pending_verifikasi', $payment->fresh()->status_pembayaran);

        $manager()->callTableAction('verifikasi_lunas', $payment, data: $this->skpdData() + ['nominal_disetor' => 290000000, 'catatan_selisih' => 'Potongan administrasi bank Rp 10 jt.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('lunas', $payment->fresh()->status_pembayaran);
        $this->assertTrue($booking->fresh()->isFirstPaymentSettled());
        $this->assertEquals(290000000, $booking->fresh()->nominal_disetor_pertama);
        $this->assertStringContainsString('Potongan administrasi', (string) $payment->fresh()->catatan);
    }

    public function test_verifying_an_ordinary_document_needs_no_deposit_form(): void
    {
        $booking = $this->booking('sekaligus', 3, 100000000);
        $document = BookingDocument::create([
            'booking_id' => $booking->id,
            'booking_requirement_id' => BookingRequirement::where('kode', 'REQ_KTP')->firstOrFail()->id,
            'file_path' => 'booking-documents/x.pdf',
            'file_name' => 'x.pdf',
            'file_size' => 100,
            'status_verifikasi' => 'pending',
        ]);

        Livewire::actingAs($this->admin)
            ->test(DocumentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => EditBooking::class])
            ->callTableAction('verifikasi', $document)
            ->assertHasNoTableActionErrors();

        $this->assertSame('verified', $document->fresh()->status_verifikasi);
    }
}
