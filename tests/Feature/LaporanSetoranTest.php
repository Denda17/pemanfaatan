<?php

namespace Tests\Feature;

use App\Filament\Resources\LaporanSetoranResource\Pages\ListLaporanSetoran;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use App\Services\LaporanSetoranExporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Laporan Setoran: ringkasan per penyewa + rincian per setoran, boleh diunduh semua admin aktif.
 */
class LaporanSetoranTest extends TestCase
{
    use DatabaseTransactions;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $applicant = User::factory()->create(['role' => 'peminat']);
        $this->booking = Booking::create([
            'asset_id' => Asset::factory()->create(['status_ketersediaan' => 'tersewa', 'nama_objek' => 'Gedung Uji Laporan'])->id,
            'user_id' => $applicant->id,
            'nama_pemohon' => '=1+1',
            'email' => $applicant->email,
            'nomor_whatsapp' => '081234567890',
            'tipe_pemohon' => 'perorangan',
            'nik' => '0123456789012345',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'bertahap',
            'status' => 'contract_signed',
            'total_nilai_sewa' => 200000000,
            'tanggal_booking' => now(),
        ]);

        $this->payment(1, 'lunas', 100000000, 100000000);
        $this->payment(2, 'menunggu_pembayaran', 100000000, null, now()->subDays(3)->toDateString());
    }

    private function payment(int $termin, string $status, float $kewajiban, ?float $disetor, ?string $jatuhTempo = null): BookingPayment
    {
        $payment = BookingPayment::create([
            'booking_id' => $this->booking->id,
            'termin_ke' => $termin,
            'tahun_ke' => 'Tahun ke-'.$termin,
            'nominal_kewajiban' => $kewajiban,
            'status_pembayaran' => $status,
            'tanggal_jatuh_tempo' => $jatuhTempo,
        ]);

        if ($status === 'lunas') {
            $payment->settlementUnlocked = true;
            $payment->update(['nominal_disetor' => $disetor, 'tanggal_bayar' => now()->toDateString(), 'id_registrasi_skpd' => '2132730312266083']);
        }

        return $payment;
    }

    private function admin(bool $kepala = false, bool $active = true): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => $active, 'is_kepala_uptd' => $kepala]);
    }

    public function test_every_active_admin_including_kepala_can_open_but_not_applicants_or_inactive_admins(): void
    {
        $this->actingAs($this->admin())->get('/admin/laporan-setoran')->assertOk();
        $this->actingAs($this->admin(kepala: true))->get('/admin/laporan-setoran')->assertOk();
        $this->actingAs($this->admin(active: false))->get('/admin/laporan-setoran')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'peminat']))->get('/admin/laporan-setoran')->assertForbidden();
    }

    public function test_workbook_has_summary_and_detail_sheets_with_totals(): void
    {
        $exporter = app(LaporanSetoranExporter::class);
        $rows = $exporter->rows(BookingPayment::query()->where('booking_id', $this->booking->id));
        $book = $exporter->spreadsheet($rows);

        $this->assertSame(['Ringkasan per Penyewa', 'Rincian Setoran'], $book->getSheetNames());

        $summary = $rows['summary'][0];
        $this->assertSame(2, $summary['Jumlah Termin']);
        $this->assertSame(1, $summary['Termin Lunas']);
        $this->assertEquals(200000000, $summary['Total Kewajiban (Rp)']);
        $this->assertEquals(100000000, $summary['Total Disetor (Rp)']);
        $this->assertEquals(100000000, $summary['Sisa Kewajiban (Rp)']);

        $this->assertCount(2, $rows['detail']);
        $this->assertSame('2132730312266083', $rows['detail'][0]['ID Registrasi SKPD']);
        $this->assertNull($rows['detail'][1]['Nominal Disetor (Rp)']);

        $detailSheet = $book->getSheetByName('Rincian Setoran');
        $totalRow = count($rows['detail']) + 2;
        $headers = array_keys($rows['detail'][0]);
        $col = array_search('Nominal Kewajiban (Rp)', $headers, true) + 1;
        $this->assertStringStartsWith('=SUM(', (string) $detailSheet->getCell([$col, $totalRow])->getValue());
    }

    public function test_identity_and_contact_are_excluded_unless_requested_and_text_is_never_a_formula(): void
    {
        $exporter = app(LaporanSetoranExporter::class);
        $query = fn () => BookingPayment::query()->where('booking_id', $this->booking->id);

        $plain = $exporter->rows($query());
        $this->assertArrayNotHasKey('NIK', $plain['detail'][0]);
        $this->assertArrayNotHasKey('Nomor WhatsApp', $plain['detail'][0]);

        $full = $exporter->rows($query(), withIdentity: true, withContact: true);
        $this->assertSame('0123456789012345', $full['detail'][0]['NIK']);
        $this->assertArrayHasKey('Nomor WhatsApp', $full['summary'][0]);

        $cell = $exporter->spreadsheet($plain)->getSheetByName('Rincian Setoran')->getCell('C2');
        $this->assertSame('=1+1', $cell->getValue());
        $this->assertSame('s', $cell->getDataType());
    }

    public function test_export_action_downloads_and_writes_audit_log(): void
    {
        $admin = $this->admin(kepala: true);

        Livewire::actingAs($admin)
            ->test(ListLaporanSetoran::class)
            ->callAction('ekspor_excel', ['sertakan_identitas' => true, 'sertakan_kontak' => false])
            ->assertFileDownloaded();

        $log = AuditLog::where('action', 'ekspor_laporan_setoran')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertTrue($log->new_values['sertakan_identitas']);
        $this->assertFalse($log->new_values['sertakan_kontak']);
    }

    public function test_arrears_filter_lists_only_overdue_unsettled_payments(): void
    {
        $overdue = BookingPayment::where('booking_id', $this->booking->id)->where('termin_ke', 2)->firstOrFail();
        $settled = BookingPayment::where('booking_id', $this->booking->id)->where('termin_ke', 1)->firstOrFail();

        Livewire::actingAs($this->admin())
            ->test(ListLaporanSetoran::class)
            ->filterTable('tunggakan', true)
            ->assertCanSeeTableRecords([$overdue])
            ->assertCanNotSeeTableRecords([$settled]);
    }
}
