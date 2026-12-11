<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BeautyContestTimelineTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeBooking(array $attributes): Booking
    {
        $user = User::factory()->create(['role' => 'user']);
        $asset = Asset::factory()->create(['nama_objek' => 'Ruko Braga Blok B-2', 'status_ketersediaan' => 'tersedia']);

        return Booking::create(array_merge([
            'asset_id' => $asset->id,
            'user_id' => $user->id,
            'nama_pemohon' => $user->name,
            'nomor_whatsapp' => '081234567891',
            'email' => $user->email,
            'tipe_pemohon' => 'perorangan',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'status' => 'document_review',
            'tanggal_booking' => now(),
        ], $attributes));
    }

    public function test_rejected_contest_participant_can_open_the_selection_minutes(): void
    {
        $loser = $this->makeBooking([
            'status' => 'rejected',
            'beauty_contest_status' => 'completed',
            'beauty_contest_berita_acara_path' => 'booking-documents/ba.pdf',
            'alasan_penolakan' => 'Tidak terpilih dalam seleksi Beauty Contest.',
        ]);

        $this->actingAs($loser->user)
            ->get(route('booking.status', $loser->kode_booking))
            ->assertOk()
            ->assertSee('Lihat Berita Acara Seleksi')
            ->assertSee(route('booking.beauty-contest.berita-acara', $loser), false)
            ->assertSee('id="panel-seleksi"', false);
    }

    public function test_rejected_contest_participant_without_minutes_sees_no_download_button(): void
    {
        $loser = $this->makeBooking([
            'status' => 'rejected',
            'beauty_contest_status' => 'completed',
            'alasan_penolakan' => 'Tidak terpilih dalam seleksi Beauty Contest.',
        ]);

        $this->actingAs($loser->user)
            ->get(route('booking.status', $loser->kode_booking))
            ->assertOk()
            ->assertDontSee('Lihat Berita Acara Seleksi');
    }

    public function test_step_two_links_to_the_selection_panel_and_explains_the_possible_contest(): void
    {
        $booking = $this->makeBooking(['status' => 'document_review']);

        $this->actingAs($booking->user)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('data-step-targets="panel-seleksi,berkas-persyaratan"', false)
            ->assertSee('dilakukan seleksi beauty contest');
    }

    public function test_applicant_who_continues_without_a_contest_is_told_so(): void
    {
        $booking = $this->makeBooking(['status' => 'document_review']);
        $booking->statusHistories()->create([
            'from_status' => 'beauty_contest',
            'to_status' => 'document_review',
            'source' => 'sistem',
            'reason' => 'Tidak ada lagi pesaing pada objek ini, sehingga pengajuan dilanjutkan tanpa seleksi beauty contest.',
        ]);

        $this->actingAs($booking->user)
            ->get(route('booking.status', $booking->kode_booking))
            ->assertOk()
            ->assertSee('lanjut tanpa seleksi')
            ->assertDontSee('dilakukan seleksi beauty contest');
    }
}
