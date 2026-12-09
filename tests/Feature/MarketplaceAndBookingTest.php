<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Models\Asset;
use App\Models\AssetPemanfaatan;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Models\Regulation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\ProvidesApplicantIdentity;
use Tests\TestCase;

class MarketplaceAndBookingTest extends TestCase
{
    use DatabaseTransactions;
    use ProvidesApplicantIdentity;

    public function test_home_page_is_accessible_and_displays_stats(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Marketplace Pemanfaatan');
        $response->assertSee('Aset Terdata');
        $response->assertSee('Alur Pemanfaatan BMD yang Mudah');
    }

    public function test_catalog_page_is_accessible_and_filters_work(): void
    {
        $response = $this->get('/katalog');
        $response->assertStatus(200);
        $response->assertSee('Katalog Pemanfaatan Aset Daerah');
        $response->assertSee('Peta Interaktif Sebaran Aset BMD Jabar');

        // Test with city filter
        $cityResponse = $this->get('/katalog?kabupaten_kota=Kota+Bandung');
        $cityResponse->assertStatus(200);
    }

    public function test_aset_siap_sewa_page_loads_with_available_map_and_dual_actions(): void
    {
        $response = $this->get('/aset-siap-sewa');
        $response->assertStatus(200);
        $response->assertSee('Katalog Aset Daerah Siap Sewa');
        $response->assertSee('Peta Interaktif Sebaran Aset BMD Siap Sewa');
        $response->assertSee('Siap Sewa');
    }

    public function test_asset_detail_page_loads_with_specifications(): void
    {
        $asset = Asset::first();
        $this->assertNotNull($asset);

        $response = $this->get('/aset/'.$asset->slug);

        $response->assertStatus(200);
        $response->assertSee($asset->nama_objek);
        $response->assertSee('Spesifikasi Fisik Objek BMD');
        $response->assertSee('Formulir Booking Minat Sewa');
    }

    public function test_user_can_submit_booking_via_marketplace_form(): void
    {
        $asset = Asset::where('status_ketersediaan', 'tersedia')->where('tipe_aset', 'tunggal')->first();
        if (! $asset) {
            $asset = Asset::where('tipe_aset', 'tunggal')->first() ?? Asset::first();
            $asset->update(['status_ketersediaan' => 'tersedia', 'tipe_aset' => 'tunggal']);
        }

        $user = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
        ]);

        $postData = [
            'tipe_pemohon' => 'badan_usaha',
            'nama_pemohon' => 'Dedi Koswara',
            'nomor_whatsapp' => '08122334455',
            ...$this->identityFields('badan_usaha'),
            'nama_instansi' => 'CV Kreatif Sinergi Jabar',
            'jabatan_pemohon' => 'Direktur Utama',
            'email' => 'dedi@kreatifjabar.com',
            'rencana_peruntukan' => 'Pusat Inkubasi Bisnis & Coffee Shop Komunitas',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'bertahap',
            'nilai_sewa_tahunan' => 60000000,
        ];

        // Tamu tanpa login dialihkan ke halaman login
        $guestResponse = $this->post('/aset/'.$asset->slug.'/booking', $postData);
        $guestResponse->assertRedirect(route('login'));

        // Pengguna terautentikasi berhasil mengirim pengajuan booking
        $response = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', $postData);

        $booking = Booking::where('nomor_whatsapp', '08122334455')->latest()->first();
        $this->assertNotNull($booking);
        $this->assertEquals($user->id, $booking->user_id);
        $this->assertEquals('badan_usaha', $booking->tipe_pemohon);
        $this->assertEquals('CV Kreatif Sinergi Jabar', $booking->nama_instansi);
        $this->assertEquals('Direktur Utama', $booking->jabatan_pemohon);
        $this->assertEquals('pending', $booking->status);
        $this->assertEquals(2, $booking->durasi_sewa_tahun);
        $this->assertEquals('bertahap', $booking->skema_pembayaran);
        $this->assertStringStartsWith('BK-', $booking->kode_booking);

        $response->assertRedirect(route('booking.status', $booking->kode_booking));

        // Cek status aset otomatis berubah
        $asset->refresh();
        $this->assertEquals('proses_booking', $asset->status_ketersediaan);
    }

    public function test_booking_more_than_five_years_requires_business_proposal(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $asset = Asset::where('status_ketersediaan', 'tersedia')->where('tipe_aset', 'tunggal')->first() ?? Asset::where('tipe_aset', 'tunggal')->first() ?? Asset::first();
        $asset->update(['status_ketersediaan' => 'tersedia', 'tipe_aset' => 'tunggal']);

        $user = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
        ]);

        // 1. Durasi > 5 tahun tanpa proposal bisnis ditolak validasi
        $failResponse = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Budi Sudarsono',
            'nomor_whatsapp' => '081399887766',
            'rencana_peruntukan' => 'Pusat Distribusi Logistik Regional',
            'durasi_sewa_tahun' => 10,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ]);
        $failResponse->assertSessionHasErrors('proposal_bisnis');

        // Durasi sewa > 10 tahun ditolak validasi batas maksimal
        $overLimitResponse = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Budi Sudarsono',
            'nomor_whatsapp' => '081399887766',
            'rencana_peruntukan' => 'Pusat Distribusi Logistik Regional',
            'durasi_sewa_tahun' => 11,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ]);
        $overLimitResponse->assertSessionHasErrors('durasi_sewa_tahun');

        // 2. Durasi > 5 tahun dengan melampirkan proposal bisnis diterima
        $file = UploadedFile::fake()->create('proposal_rencana_bisnis.pdf', 1024, 'application/pdf');

        $successResponse = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Budi Sudarsono',
            'nomor_whatsapp' => '081399887766',
            'rencana_peruntukan' => 'Pusat Distribusi Logistik Regional',
            'durasi_sewa_tahun' => 10,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'proposal_bisnis' => $file,
        ]);

        $booking = Booking::where('nomor_whatsapp', '081399887766')->latest()->first();
        $this->assertNotNull($booking);
        $this->assertEquals(10, $booking->durasi_sewa_tahun);
        $this->assertEquals('sekaligus', $booking->skema_pembayaran);
        $this->assertNotNull($booking->proposal_bisnis_path);
        Storage::disk('local')->assertExists($booking->proposal_bisnis_path);

        // Dokumen proposal juga otomatis masuk ke tabel booking_documents
        $proposalReq = BookingRequirement::where('kode', 'REQ_PROPOSAL')->first();
        $this->assertDatabaseHas('booking_documents', [
            'booking_id' => $booking->id,
            'booking_requirement_id' => $proposalReq->id,
            'file_name' => 'proposal_rencana_bisnis.pdf',
        ]);

        $successResponse->assertRedirect(route('booking.status', $booking->kode_booking));
    }

    public function test_my_bookings_dashboard_and_booking_status_authorization(): void
    {
        $applicant1 = User::factory()->create([
            'name' => 'Pemohon Pertama',
            'email' => 'pemohon1_'.uniqid().'@example.com',
            'phone' => '081111222333',
            'role' => 'peminat',
            'is_active' => true,
        ]);

        $applicant2 = User::factory()->create([
            'name' => 'Pemohon Kedua',
            'email' => 'pemohon2_'.uniqid().'@example.com',
            'phone' => '082222333444',
            'role' => 'peminat',
            'is_active' => true,
        ]);

        $asset = Asset::where('status_ketersediaan', 'tersedia')->first() ?? Asset::first();

        $booking = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $applicant1->id,
            'nama_pemohon' => $applicant1->name,
            'email' => $applicant1->email,
            'nomor_whatsapp' => $applicant1->phone,
            'rencana_peruntukan' => 'Outlet Kuliner dan Co-working Space',
            'durasi_sewa_tahun' => 2,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        // 1. Tamu tanpa login dialihkan ke halaman login saat akses /pengajuan-saya
        $guestResponse = $this->get('/pengajuan-saya');
        $guestResponse->assertRedirect(route('login'));

        // 2. Pemohon 1 login dan melihat daftar permohonannya
        $myBookingsResponse = $this->actingAs($applicant1, 'web')->get('/pengajuan-saya');
        $myBookingsResponse->assertStatus(200);
        $myBookingsResponse->assertSee('Daftar Pengajuan Sewa Saya');
        $myBookingsResponse->assertSee($booking->kode_booking);
        $myBookingsResponse->assertSee($asset->nama_objek);
        $myBookingsResponse->assertSee('Menunggu Tindak Lanjut');

        // 3. Pemohon 1 dapat melihat detail status pengajuannya sendiri
        $statusDetail = $this->actingAs($applicant1, 'web')->get('/status-booking/'.$booking->kode_booking);
        $statusDetail->assertStatus(200);
        $statusDetail->assertSee($booking->kode_booking);
        $statusDetail->assertSee('Linimasa Progres Permohonan');
        $statusDetail->assertSee('Daftar Berkas Persyaratan Sewa');

        // 4. Pemohon 2 TIDAK BISA mengakses status booking milik Pemohon 1 (403 Forbidden)
        // Bahkan jika Pemohon 2 memiliki nomor telepon / WA yang sama dengan Pemohon 1
        $applicant2->update(['phone' => $applicant1->phone]);
        $forbiddenResponse = $this->actingAs($applicant2, 'web')->get('/status-booking/'.$booking->kode_booking);
        $forbiddenResponse->assertStatus(403);

        $applicant2MyBookings = $this->actingAs($applicant2, 'web')->get('/pengajuan-saya');
        $applicant2MyBookings->assertStatus(200);
        $applicant2MyBookings->assertDontSee($booking->kode_booking);

        // 5. Admin UPTD dapat mengakses status booking pemohon manapun
        $admin = User::where('role', 'admin')->first();
        $adminResponse = $this->actingAs($admin, 'web')->get('/status-booking/'.$booking->kode_booking);
        $adminResponse->assertStatus(200);
        $adminResponse->assertSee($booking->kode_booking);

        // 6. Rute legacy /status-booking mengalihkan user login ke /pengajuan-saya
        $redirectResponse = $this->actingAs($applicant1, 'web')->get('/status-booking');
        $redirectResponse->assertRedirect(route('booking.my'));
    }

    public function test_admin_uptd_can_access_filament_panel_and_records(): void
    {
        $admin = User::where('email', 'admin@pemanfaatan.jabarprov.go.id')->first()
            ?? User::where('role', 'admin')->first();
        $this->assertNotNull($admin);

        $response = $this->actingAs($admin, 'web')->get('/admin');
        $response->assertStatus(200);

        $bookingList = $this->actingAs($admin, 'web')->get('/admin/bookings');
        $bookingList->assertStatus(200);

        $booking = Booking::first();
        if ($booking) {
            $bookingEdit = $this->actingAs($admin, 'web')->get('/admin/bookings/'.$booking->id.'/edit');
            $bookingEdit->assertStatus(200);
            $bookingEdit->assertSee('Petugas Verifikator UPTD');

            // Verifikasi dropdown petugas_uptd_id hanya memuat user dengan role admin
            $component = Livewire::actingAs($admin)
                ->test(EditBooking::class, ['record' => $booking->id]);

            $form = $component->instance()->form;
            $petugasField = $form->getFlatFields()['petugas_uptd_id'] ?? null;
            $this->assertNotNull($petugasField);

            $options = $petugasField->getOptions();
            $adminIds = User::where('role', 'admin')->pluck('id')->toArray();
            $peminatIds = User::where('role', 'peminat')->pluck('id')->toArray();

            $this->assertNotEmpty($options);
            foreach (array_keys($options) as $optId) {
                $this->assertContains((int) $optId, $adminIds, "ID {$optId} pada opsi petugas_uptd_id harus ber-role admin.");
                $this->assertNotContains((int) $optId, $peminatIds, "ID peminat {$optId} tidak boleh muncul di opsi petugas verifikator.");
            }
        }

        $assetList = $this->actingAs($admin, 'web')->get('/admin/assets');
        $assetList->assertStatus(200);

        $pemanfaatanList = $this->actingAs($admin, 'web')->get('/admin/asset-pemanfaatans');
        $pemanfaatanList->assertStatus(200);
        $pemanfaatanList->assertSee('Pindai Jatuh Tempo');

        $regulationList = $this->actingAs($admin, 'web')->get('/admin/regulations');
        $regulationList->assertStatus(200);
        $regulationList->assertSee('Dasar Hukum & SOP');
    }

    public function test_asset_detail_page_contains_permendagri_calculator(): void
    {
        $asset = Asset::where('status_ketersediaan', 'tersedia')->first();
        if (! $asset) {
            $asset = Asset::first();
            $asset->update(['status_ketersediaan' => 'tersedia']);
        }
        $this->assertNotNull($asset);

        // 1. Publik / Tamu melihat simulasi tarif tanpa diskon kategori dan tanpa teks tarif penuh 100%
        $response = $this->get('/aset/'.$asset->slug);
        $response->assertStatus(200);
        $response->assertSee('Simulasi Tarif Sewa BMD');
        $response->assertSee('Permendagri No. 7/2024');
        $response->assertDontSee('Tarif Penuh 100%');
        $response->assertSee('Durasi Sewa');
        $response->assertSee('Gunakan Hasil Simulasi pada Formulir');
        $response->assertDontSee('Pelaku Usaha Mikro, Kecil');
        $response->assertDontSee('Insentif Afirmatif');

        // 2. Pemohon terautentikasi dapat melihat formulir booking lengkap dengan skema pembayaran dan proposal bisnis
        $user = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
        ]);

        $authResponse = $this->actingAs($user, 'web')->get('/aset/'.$asset->slug);
        $authResponse->assertStatus(200);
        $authResponse->assertSee('Formulir Booking Minat Sewa');
        $authResponse->assertSee('Skema Pembayaran');
        $authResponse->assertSee('Dibayar Full Sekaligus');
        $authResponse->assertSee('Pembayaran Bertahap');
        $authResponse->assertSee('Dokumen Proposal Bisnis');
    }

    public function test_rented_asset_disables_booking_button_and_blocks_submission(): void
    {
        $rentedAsset = Asset::where('status_ketersediaan', 'tersewa')->first();
        $this->assertNotNull($rentedAsset, 'Harus ada aset berstatus tersewa.');

        // 1. Detail aset tersewa tetap dapat diakses dengan sukses
        $detailResponse = $this->get('/aset/'.$rentedAsset->slug);
        $detailResponse->assertStatus(200);
        $detailResponse->assertSee($rentedAsset->nama_objek);
        $detailResponse->assertSee('Objek ini Berstatus Tersewa Aktif');
        $detailResponse->assertSee('Aset Sedang Tersewa Aktif');

        // 2. Pada halaman beranda & katalog, aset tersewa menampilkan indikator disabled
        $homeResponse = $this->get('/');
        $homeResponse->assertStatus(200);
        $homeResponse->assertSee('Tersewa');

        $catalogResponse = $this->get('/katalog');
        $catalogResponse->assertStatus(200);
        $catalogResponse->assertSee('Detail Aset');

        // 3. Pengajuan booking untuk aset berstatus tersewa diblokir
        $user = User::factory()->create(['role' => 'peminat']);
        $postData = [
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Ujang Rented Test',
            'nomor_whatsapp' => '081999888777',
            'rencana_peruntukan' => 'Uji Coba Booking Aset Tersewa',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ];
        $bookingResponse = $this->actingAs($user, 'web')->post('/aset/'.$rentedAsset->slug.'/booking', $postData);
        $bookingResponse->assertSessionHas('error', 'Maaf, aset ini sedang dalam masa sewa aktif.');
    }

    public function test_multi_photo_gallery_and_site_plan_render_on_asset_detail(): void
    {
        $asset = Asset::first();
        $this->assertNotNull($asset);

        // Berikan site plan dan galeri untuk pengujian
        $asset->update([
            'site_plan_url' => 'assets/site-plans/sample-plan.jpg',
            'foto_galeri' => [
                'https://images.unsplash.com/photo-1500382017468-9049fed747ef',
                'https://images.unsplash.com/photo-1486406146926-c627a92ad1ab',
            ],
        ]);

        $response = $this->get('/aset/'.$asset->slug);
        $response->assertStatus(200);
        $response->assertSee('Foto Lapangan');
        $response->assertSee('Denah Tapak / Site Plan');
        $response->assertSee('gallery-thumb-btn', false);
    }

    public function test_kasda_payments_relation_and_tracking_work(): void
    {
        $lease = AssetPemanfaatan::where('kategori_status', 'sewa_aktif')->first();
        $this->assertNotNull($lease);

        $this->assertGreaterThan(0, $lease->payments()->count());
        $this->assertGreaterThan(0, $lease->total_disetor);
        $this->assertGreaterThanOrEqual(0, $lease->persentase_pelunasan);

        $payment = $lease->payments()->where('status_pembayaran', 'lunas')->first();
        $this->assertNotNull($payment);
        $this->assertStringStartsWith('STS-', $payment->nomor_sts);
        $this->assertEquals('Lunas (Disetor Kasda)', $payment->status_label);
    }

    public function test_check_expiring_leases_command_runs_successfully(): void
    {
        $exitCode = Artisan::call('bmd:check-expiring-leases');
        $this->assertEquals(0, $exitCode);
    }

    public function test_dasar_hukum_page_loads_with_all_regulations_and_filters(): void
    {
        // 1. Indeks regulasi
        $response = $this->get('/dasar-hukum');
        $response->assertStatus(200);
        $response->assertSee('Dasar Hukum & Regulasi Pemanfaatan BMD');
        $response->assertSee('Nomor 3 Tahun 2026');
        $response->assertSee('Nomor 20 Tahun 2021');
        $response->assertSee('Permendagri');
        $response->assertSee('Nomor 28 Tahun 2020');
        $response->assertSee('Peraturan Pemerintah (PP)');

        // 2. Filter kategori daerah
        $filterResponse = $this->get('/dasar-hukum?kategori=daerah');
        $filterResponse->assertStatus(200);
        $filterResponse->assertSee('Nomor 3 Tahun 2026');
        $filterResponse->assertDontSee('Permendagri No 7 Tahun 2024');

        // 3. Pencarian kata kunci
        $searchResponse = $this->get('/dasar-hukum?q=insentif');
        $searchResponse->assertStatus(200);
        $searchResponse->assertSee('Permendagri');
    }

    public function test_regulation_preview_and_download_stream_pdf(): void
    {
        // 1. Inline preview
        $preview = $this->get('/dasar-hukum/preview/perda-jabar-3-2026');
        $preview->assertStatus(200);
        $preview->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline', (string) $preview->headers->get('Content-Disposition'));

        // 2. Unduh PDF
        $download = $this->get('/dasar-hukum/unduh/perda-jabar-3-2026');
        $download->assertStatus(200);
        $download->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        // 3. Non-existent slug returns 404
        $invalid = $this->get('/dasar-hukum/preview/slug-tidak-valid');
        $invalid->assertStatus(404);
    }

    public function test_admin_can_create_and_publish_sop_document(): void
    {
        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);

        // Akses halaman tambah regulasi di Filament
        $createPage = $this->actingAs($admin, 'web')->get('/admin/regulations/create');
        $createPage->assertStatus(200);

        // Buat record SOP baru
        $sop = Regulation::updateOrCreate(
            ['slug' => 'sop-survei-lapangan-2026'],
            [
                'nomor' => 'SOP/05/UPTD/2026',
                'tahun' => 2026,
                'jenis' => 'Standar Operasional Prosedur (SOP)',
                'tingkat' => 'sop',
                'penerbit' => 'UPTD Pengamanan dan Pemanfaatan Aset Jabar',
                'judul' => 'SOP Pelaksanaan Survei Lapangan dan Verifikasi Fisik Aset Sewa',
                'deskripsi' => 'Panduan alur petugas lapangan dan peminat sewa dalam pengecekan fisik tanah dan bangunan.',
                'poin_kunci' => [
                    'Waktu survei maksimal 3 hari kerja setelah pengajuan booking',
                    'Berita Acara Peninjauan Lapangan (BAPL) ditandatangani kedua pihak',
                ],
                'file_path' => 'regulasi-docs/Perda Provinsi Jawa Barat Nomor 3 Tahun 2026.pdf',
                'disk' => 'public',
                'download_name' => 'SOP-Survei-Lapangan-UPTD-2026.pdf',
                'badge_color' => 'amber',
                'urutan' => 7,
                'is_active' => true,
            ]
        );

        // Pastikan tampil di portal publik kategori SOP
        $publicSop = $this->get('/dasar-hukum?kategori=sop');
        $publicSop->assertStatus(200);
        $publicSop->assertSee('SOP/05/UPTD/2026');
        $publicSop->assertSee('SOP Pelaksanaan Survei Lapangan');
        $publicSop->assertSee('Internal SOP');

        // Pastikan dokumen dapat dipratinjau
        $sopPreview = $this->get('/dasar-hukum/preview/'.$sop->slug);
        $sopPreview->assertStatus(200);
        $sopPreview->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_user_registration_requires_login_and_does_not_auto_login(): void
    {
        $regResponse = $this->get('/daftar');
        $regResponse->assertStatus(200);
        $regResponse->assertSee('Buat Akun Portal Pemanfaatan');
        $regResponse->assertSee('Nama Lengkap');
        $regResponse->assertSee('Nomor WhatsApp Aktif');
        $regResponse->assertDontSee('Kategori Pemohon');
        $regResponse->assertSee('Pernyataan Keabsahan Data', false);
        $regResponse->assertSee('disabled', false);

        $email = 'ahmad_'.uniqid().'@ptpasundan.co.id';
        $registerData = [
            'name' => 'Ahmad Subagja',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'phone' => '081298765432',
        ];

        // 1. Tanpa ceklis pernyataan keabsahan, registrasi ditolak
        $invalidResponse = $this->post('/daftar', $registerData);
        $invalidResponse->assertSessionHasErrors('agree');

        // 2. Dengan ceklis keabsahan disetujui, pendaftaran berhasil
        $registerData['agree'] = '1';
        $postResponse = $this->post('/daftar', $registerData);

        // Harus dialihkan ke halaman login, BUKAN langsung login
        $postResponse->assertRedirect(route('login'));
        $postResponse->assertSessionHas('success');
        $this->assertFalse(Auth::check(), 'User tidak boleh langsung login otomatis setelah mendaftar.');

        // 3. Data tersimpan di database dengan role peminat
        $createdUser = User::where('email', $email)->first();
        $this->assertNotNull($createdUser);
        $this->assertEquals('peminat', $createdUser->role);
        $this->assertEquals('Ahmad Subagja', $createdUser->name);
        $this->assertEquals('081298765432', $createdUser->phone);

        // 4. User pemohon login manual di formulir terpadu -> diarahkan ke Pengajuan Saya
        $loginPage = $this->get('/masuk');
        $loginPage->assertStatus(200);
        $loginPage->assertSee('Masuk ke Akun Anda');
        $loginPage->assertSee('Portal Masuk Terpadu');

        $loginResponse = $this->post('/masuk', [
            'email' => $email,
            'password' => 'password123',
        ]);
        $loginResponse->assertRedirect(route('booking.my'));
        $this->assertTrue(Auth::check());
        $this->assertEquals($createdUser->id, Auth::id());

        // 5. Logout
        $logoutResponse = $this->post('/keluar');
        $logoutResponse->assertRedirect(route('home'));
        $this->assertFalse(Auth::check());
    }

    public function test_inactive_user_cannot_login(): void
    {
        $email = 'suspended_'.uniqid().'@mitra.com';
        $inactiveUser = User::factory()->create([
            'email' => $email,
            'password' => bcrypt('password123'),
            'is_active' => false,
            'role' => 'peminat',
        ]);

        $loginResponse = $this->post('/masuk', [
            'email' => $email,
            'password' => 'password123',
        ]);

        $loginResponse->assertSessionHasErrors('email');
        $this->assertFalse(Auth::check());
    }

    public function test_admin_can_access_user_management_in_filament(): void
    {
        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);

        $response = $this->actingAs($admin, 'web')->get('/admin/users');
        $response->assertStatus(200);
        $response->assertSee('Manajemen Pengguna');

        $createResponse = $this->actingAs($admin, 'web')->get('/admin/users/create');
        $createResponse->assertStatus(200);
    }

    public function test_unified_login_redirects_admin_to_dashboard_and_regular_user_to_my_bookings(): void
    {
        // 1. Akses URL legacy admin login otomatis redirect ke portal login terpadu
        $adminLoginRedirect = $this->get('/admin/login');
        $adminLoginRedirect->assertRedirect(route('login'));

        // 2. Admin login via formulir terpadu -> diarahkan ke dashboard Filament /admin
        $admin = User::where('role', 'admin')->first();
        $this->assertNotNull($admin);

        $adminPost = $this->post('/masuk', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $adminPost->assertRedirect('/admin');
        $this->assertEquals($admin->id, Auth::id());

        // Saat admin sedang login dan membuka /masuk, otomatis dilempar ke /admin
        $alreadyLoggedInAdmin = $this->get('/masuk');
        $alreadyLoggedInAdmin->assertRedirect('/admin');

        // Logout
        $this->post('/keluar');
        $this->assertFalse(Auth::check());

        // 3. Pemohon login via formulir terpadu -> diarahkan ke Pengajuan Saya
        $peminat = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);

        $peminatPost = $this->post('/masuk', [
            'email' => $peminat->email,
            'password' => 'password',
        ]);
        $peminatPost->assertRedirect(route('booking.my'));

        // Saat pemohon sedang login dan membuka /masuk, otomatis dilempar ke Pengajuan Saya
        $alreadyLoggedInPeminat = $this->get('/masuk');
        $alreadyLoggedInPeminat->assertRedirect(route('booking.my'));
    }

    public function test_booking_form_adapts_for_individual_vs_business_applicant(): void
    {
        $asset = Asset::where('status_ketersediaan', 'tersedia')->where('tipe_aset', 'tunggal')->first() ?? Asset::where('tipe_aset', 'tunggal')->first() ?? Asset::first();
        $asset->update(['status_ketersediaan' => 'tersedia', 'tipe_aset' => 'tunggal']);

        $user = User::factory()->create([
            'role' => 'peminat',
            'is_active' => true,
        ]);

        // 1. Tampilan formulir memuat pemilih kategori pemohon (Perorangan vs Badan Usaha) secara dinamis
        $res = $this->actingAs($user, 'web')->get('/aset/'.$asset->slug);
        $res->assertStatus(200);
        $res->assertSee('Kategori Pemohon Sewa');
        $res->assertSee('Perorangan');
        $res->assertSee('Badan Usaha');
        $res->assertSee('Nama Badan Usaha / Perusahaan');
        $res->assertSee('Jabatan Pemohon dalam Badan Usaha');

        // 2. Pemohon memilih Badan Usaha tetapi tidak mengisi nama instansi/perusahaan -> ditolak validasi
        $failBusiness = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'badan_usaha',
            ...$this->identityFields('badan_usaha'),
            'nama_pemohon' => 'Ahmad Subagja',
            'nomor_whatsapp' => '081298765432',
            'nama_instansi' => '', // kosong
            'rencana_peruntukan' => 'Pengembangan Kantor Cabang',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ]);
        $failBusiness->assertSessionHasErrors('nama_instansi');

        // 3. Pemohon memilih Badan Usaha dengan nama instansi lengkap -> berhasil tersimpan
        $successBusiness = $this->actingAs($user, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'badan_usaha',
            'nama_pemohon' => 'Ahmad Subagja',
            'nomor_whatsapp' => '081298765432',
            'nama_instansi' => 'PT Pasundan Investama Mandiri',
            'jabatan_pemohon' => 'Direktur Utama',
            ...$this->identityFields('badan_usaha'),
            'rencana_peruntukan' => 'Pengembangan Kantor Cabang',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ]);

        $bookingBiz = Booking::where('nomor_whatsapp', '081298765432')->latest()->first();
        $this->assertNotNull($bookingBiz);
        $this->assertEquals('badan_usaha', $bookingBiz->tipe_pemohon);
        $this->assertEquals('PT Pasundan Investama Mandiri', $bookingBiz->nama_instansi);
        $this->assertEquals('Direktur Utama', $bookingBiz->jabatan_pemohon);
        $this->assertTrue($bookingBiz->isBadanUsaha());

        // Kembalikan ketersediaan aset untuk perorangan test
        $asset->update(['status_ketersediaan' => 'tersedia']);
        $userIndiv = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);

        // 4. Pemohon memilih Perorangan -> otomatis nama_instansi menjadi 'Perorangan'
        $successIndiv = $this->actingAs($userIndiv, 'web')->post('/aset/'.$asset->slug.'/booking', [
            'tipe_pemohon' => 'perorangan',
            'nama_pemohon' => 'Dedi Pribadi',
            'nomor_whatsapp' => '081311223344',
            ...$this->identityFields('perorangan'),
            'rencana_peruntukan' => 'Usaha Percetakan dan Sablon',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
        ]);

        $bookingIndiv = Booking::where('nomor_whatsapp', '081311223344')->latest()->first();
        $this->assertNotNull($bookingIndiv);
        $this->assertEquals('perorangan', $bookingIndiv->tipe_pemohon);
        $this->assertEquals('Perorangan', $bookingIndiv->nama_instansi);
        $this->assertFalse($bookingIndiv->isBadanUsaha());
    }

    public function test_applicant_can_download_surat_permohonan_draft_autofill_and_raw(): void
    {
        $asset = Asset::first();
        $applicant = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $stranger = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $admin = User::where('role', 'admin')->first();

        $booking = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $applicant->id,
            'nama_pemohon' => $applicant->name,
            'nik_atau_nib' => '3201010101900001',
            'nama_instansi' => 'Perorangan',
            'nomor_whatsapp' => '081299998888',
            'email' => $applicant->email,
            'rencana_peruntukan' => 'Sentra Kuliner Kreatif',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        // 1. Pemohon berhak mengunduh draf terisi otomatis (.docx)
        $downloadRes = $this->actingAs($applicant, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-permohonan');
        $downloadRes->assertStatus(200);
        $this->assertStringContainsString('Surat_Permohonan_Sewa_', (string) $downloadRes->headers->get('Content-Disposition'));

        // 2. Pemohon dapat mengunduh mode template mentah (?mode=raw)
        $rawRes = $this->actingAs($applicant, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-permohonan?mode=raw');
        $rawRes->assertStatus(200);
        $this->assertStringContainsString('DRAFT_Surat_Permohonan_Sewa_BMD_2026.docx', (string) $rawRes->headers->get('Content-Disposition'));

        // 3. Pemohon dapat mengunduh template surat pernyataan (.docx)
        $pernyataanRes = $this->actingAs($applicant, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-pernyataan');
        $pernyataanRes->assertStatus(200);
        $this->assertStringContainsString('Template_Surat_Pernyataan_Sewa_BMD.docx', (string) $pernyataanRes->headers->get('Content-Disposition'));

        // 4. Pemohon dapat mengunduh template surat keterangan badan hukum/usaha (.docx)
        $badanHukumRes = $this->actingAs($applicant, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-badan-hukum');
        $badanHukumRes->assertStatus(200);
        $this->assertStringContainsString('Template_Surat_Keterangan_Badan_Hukum_Usaha.docx', (string) $badanHukumRes->headers->get('Content-Disposition'));

        // 5. User asing dilarang mengunduh dokumen permohonan orang lain (403)
        $forbiddenRes = $this->actingAs($stranger, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-permohonan');
        $forbiddenRes->assertStatus(403);

        $forbiddenPernyataan = $this->actingAs($stranger, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-pernyataan');
        $forbiddenPernyataan->assertStatus(403);

        // 6. Admin UPTD diperbolehkan mengunduh dokumen pemohon manapun
        $adminRes = $this->actingAs($admin, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-permohonan');
        $adminRes->assertStatus(200);

        $adminPernyataanRes = $this->actingAs($admin, 'web')->get('/status-booking/'.$booking->kode_booking.'/surat-pernyataan');
        $adminPernyataanRes->assertStatus(200);

        // Kirim isi respons seperti peramban agar berkas sementara berisi data pemohon terhapus.
        foreach ([$downloadRes, $rawRes, $adminRes] as $response) {
            $response->streamedContent();
        }
        $tempDir = storage_path('app/temp-documents');
        $this->assertSame([], glob($tempDir.'/*'.$booking->kode_booking.'_*.docx'));
    }

    public function test_applicant_can_upload_scanned_documents_and_status_becomes_pending(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $asset = Asset::first();
        $applicant = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $reqSurat = BookingRequirement::where('kode', 'REQ_SURAT_PERMOHONAN')->first();

        $booking = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $applicant->id,
            'nama_pemohon' => $applicant->name,
            'nik_atau_nib' => '3201010101900001',
            'nama_instansi' => 'Perorangan',
            'nomor_whatsapp' => '081299998888',
            'email' => $applicant->email,
            'rencana_peruntukan' => 'Kafe Literasi',
            'durasi_sewa_tahun' => 2,
            'skema_pembayaran' => 'bertahap',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        $file = UploadedFile::fake()->create('surat_permohonan_bertandatangan.pdf', 800, 'application/pdf');

        $uploadResponse = $this->actingAs($applicant, 'web')->post('/status-booking/'.$booking->kode_booking.'/upload-dokumen', [
            'booking_requirement_id' => $reqSurat->id,
            'dokumen_file' => $file,
        ]);

        $uploadResponse->assertSessionHas('success');

        $this->assertDatabaseHas('booking_documents', [
            'booking_id' => $booking->id,
            'booking_requirement_id' => $reqSurat->id,
            'file_name' => 'surat_permohonan_bertandatangan.pdf',
            'status_verifikasi' => 'pending',
        ]);
    }

    public function test_completeness_percentage_and_document_checklists_adapt_to_applicant_type_and_duration(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $asset = Asset::first();
        $userIndividu = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $userBisnis = User::factory()->create(['tipe_pemohon' => 'badan_usaha', 'role' => 'peminat']);

        // 1. Pemohon Perorangan dengan durasi <= 5 tahun (wajib 4 dokumen: Permohonan, Pernyataan, KTP, NPWP)
        $bookingIndividu = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $userIndividu->id,
            'tipe_pemohon' => 'perorangan',
            ...$this->identityFields('perorangan'),
            'nama_pemohon' => 'Ahmad Individu',
            'nama_instansi' => 'Perorangan',
            'nomor_whatsapp' => '081333444555',
            'rencana_peruntukan' => 'Toko Buku',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        $statsAwal = $bookingIndividu->getCompletenessStats();
        $this->assertEquals(4, $statsAwal['total_wajib']);
        $this->assertEquals(0, $statsAwal['total_terunggah']);
        $this->assertEquals(0, $statsAwal['persentase']);
        $this->assertFalse($statsAwal['is_complete']);

        // Unggah 1 dokumen (KTP) -> 1/4 = 25%
        $reqKtp = BookingRequirement::where('kode', 'REQ_KTP')->first();
        $fileKtp = UploadedFile::fake()->create('ktp_ahmad.pdf', 500, 'application/pdf');
        $this->actingAs($userIndividu, 'web')->post('/status-booking/'.$bookingIndividu->kode_booking.'/upload-dokumen', [
            'booking_requirement_id' => $reqKtp->id,
            'dokumen_file' => $fileKtp,
        ]);

        $stats1 = $bookingIndividu->fresh()->getCompletenessStats();
        $this->assertEquals(1, $stats1['total_terunggah']);
        $this->assertEquals(25, $stats1['persentase']);

        // 2. Pemohon Badan Usaha dengan durasi > 5 tahun (wajib 8 dokumen)
        $bookingBisnis = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $userBisnis->id,
            'tipe_pemohon' => 'badan_usaha',
            ...$this->identityFields('badan_usaha'),
            'nama_pemohon' => 'PT Harapan Bangsa',
            'nama_instansi' => 'PT Harapan Bangsa Mandiri',
            'nomor_whatsapp' => '081999777666',
            'rencana_peruntukan' => 'Pusat Logistik Terpadu',
            'durasi_sewa_tahun' => 7,
            'skema_pembayaran' => 'bertahap',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        $statsBisnis = $bookingBisnis->getCompletenessStats();
        $this->assertEquals(8, $statsBisnis['total_wajib']);

        // 3. Tampilan halaman status memuat progress bar dan kelompok dokumen
        $viewResponse = $this->actingAs($userIndividu, 'web')->get('/status-booking/'.$bookingIndividu->kode_booking);
        $viewResponse->assertStatus(200);
        $viewResponse->assertSee('Patokan Kelengkapan Dokumen');
        $viewResponse->assertSee('Berkas Template Persyaratan Resmi');
        $viewResponse->assertSee('Dokumen Pendukung Lainnya');
        $viewResponse->assertSee('Unduh Template Surat Pernyataan (.docx)');
        $viewResponse->assertSee('Unduh Template Badan Hukum/Usaha (.docx)');
        $viewResponse->assertSee('25%');
        // Pembayaran sekaligus TIDAK menampilkan card termin bertahap
        $viewResponse->assertDontSee('Ketentuan & Mekanisme Pembayaran Bertahap');

        // 4. Pembayaran bertahap menampilkan card simulasi termin dan panduan Kasda BJB
        $viewBertahap = $this->actingAs($userBisnis, 'web')->get('/status-booking/'.$bookingBisnis->kode_booking);
        $viewBertahap->assertStatus(200);
        $viewBertahap->assertSee('Ketentuan & Mekanisme Pembayaran Bertahap');
        $viewBertahap->assertSee('Skema Bertahap');
        $viewBertahap->assertSee('Simulasi Jadwal Pembayaran Termin (Durasi 7 Tahun)');
        $viewBertahap->assertSee('Termin ke-1 (Sewa Tahun ke-1)');
        $viewBertahap->assertSee('Syarat Mutlak Akad & Kunci');
        $viewBertahap->assertSee('Bank BJB');
    }

    public function test_gradual_termin_payments_and_dynamic_pad_label(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $asset = Asset::first();
        $userBertahap = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $userSekaligus = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $stranger = User::factory()->create(['tipe_pemohon' => 'perorangan', 'role' => 'peminat']);
        $admin = User::where('role', 'admin')->first();

        // 1. Booking bertahap (3 tahun)
        $bookingBertahap = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $userBertahap->id,
            'nama_pemohon' => 'Pemohon Bertahap',
            'nama_instansi' => 'Perorangan',
            'nomor_whatsapp' => '081234567890',
            'rencana_peruntukan' => 'Kafe',
            'durasi_sewa_tahun' => 3,
            'skema_pembayaran' => 'bertahap',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        // 2. Booking sekaligus (1 tahun)
        $bookingSekaligus = Booking::create([
            'asset_id' => $asset->id,
            'user_id' => $userSekaligus->id,
            'nama_pemohon' => 'Pemohon Sekaligus',
            'nama_instansi' => 'Perorangan',
            'nomor_whatsapp' => '081234567891',
            'rencana_peruntukan' => 'Kios',
            'durasi_sewa_tahun' => 1,
            'skema_pembayaran' => 'sekaligus',
            'nilai_sewa_tahunan' => 60000000,
            'status' => 'pending',
            'tanggal_booking' => now(),
        ]);

        // Panel pembayaran memakai wording sesuai skema.
        $this->actingAs($userSekaligus, 'web')->get('/status-booking/'.$bookingSekaligus->kode_booking)
            ->assertOk()->assertSee('Pelunasan Uang Sewa (Sekaligus)')->assertDontSee('Bukti Setor PAD (Pelunasan 100% Sewa)');
        $this->actingAs($userBertahap, 'web')->get('/status-booking/'.$bookingBertahap->kode_booking)
            ->assertOk()->assertSee('Termin ke-1 (Sewa Tahun ke-1)');

        // Setoran termin 1 bertahap lewat kode billing yang diterbitkan admin
        $bookingBertahap->update(['status' => 'approved']);
        $this->actingAs($userBertahap, 'web')->post('/status-booking/'.$bookingBertahap->kode_booking.'/minta-kode-termin', ['termin_ke' => 1])
            ->assertSessionHas('success');
        BookingPayment::where('booking_id', $bookingBertahap->id)->where('termin_ke', 1)
            ->update(['kode_pembayaran' => '8800000001', 'status_pembayaran' => 'kode_terbit', 'kode_diterbitkan_at' => now()]);
        $this->actingAs($userBertahap, 'web')->post('/status-booking/'.$bookingBertahap->kode_booking.'/upload-termin', [
            'termin_ke' => 1,
            'bukti_file' => UploadedFile::fake()->create('bukti_bayar_termin1.pdf', 300, 'application/pdf'),
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('booking_payments', [
            'booking_id' => $bookingBertahap->id,
            'termin_ke' => 1,
            'status_pembayaran' => 'pending_verifikasi',
        ]);

        // Termin 2 baru dapat diminta setelah sewa berjalan
        $bookingBertahap->update(['status' => 'contract_signed']);
        // Minta kode pembayaran & terbitkan kode bayar oleh admin sebelum unggah termin ke-2
        $this->actingAs($userBertahap, 'web')->post('/status-booking/'.$bookingBertahap->kode_booking.'/minta-kode-termin', [
            'termin_ke' => 2,
        ])->assertSessionHas('success');

        BookingPayment::where('booking_id', $bookingBertahap->id)
            ->where('termin_ke', 2)
            ->update([
                'kode_pembayaran' => '8800123456',
                'status_pembayaran' => 'kode_terbit',
                'kode_diterbitkan_at' => now(),
            ]);

        // Unggah mandiri bukti setor termin ke-2 oleh pemohon
        $fileTermin2 = UploadedFile::fake()->create('slip_bjb_termin2.jpg', 400, 'image/jpeg');
        $uploadTermin2 = $this->actingAs($userBertahap, 'web')->post('/status-booking/'.$bookingBertahap->kode_booking.'/upload-termin', [
            'termin_ke' => 2,
            'nomor_sts' => 'STS-2026-TERM-02',
            'tanggal_bayar' => '2026-11-20',
            'nominal_disetor' => 50000000,
            'bukti_file' => $fileTermin2,
        ]);
        $uploadTermin2->assertSessionHas('success');

        $this->assertDatabaseHas('booking_payments', [
            'booking_id' => $bookingBertahap->id,
            'termin_ke' => 2,
            'nomor_sts' => 'STS-2026-TERM-02',
            'status_pembayaran' => 'pending_verifikasi',
        ]);

        // User lain ditolak mengunggah termin pemohon lain (403)
        $fileStranger = UploadedFile::fake()->create('hack.pdf', 100, 'application/pdf');
        $forbiddenTermin = $this->actingAs($stranger, 'web')->post('/status-booking/'.$bookingBertahap->kode_booking.'/upload-termin', [
            'termin_ke' => 3,
            'bukti_file' => $fileStranger,
        ]);
        $forbiddenTermin->assertStatus(403);

        // Halaman status pemohon kini memuat info termin 2 dan tombol lihat bukti
        $resUpdated = $this->actingAs($userBertahap, 'web')->get('/status-booking/'.$bookingBertahap->kode_booking);
        $resUpdated->assertStatus(200);
        $resUpdated->assertSee('STS-2026-TERM-02');
        $resUpdated->assertSee('Menunggu Verifikasi Kasda');

        // Filament relation manager dapat dibuka oleh admin
        $filamentEdit = $this->actingAs($admin, 'web')->get('/admin/bookings/'.$bookingBertahap->id.'/edit');
        $filamentEdit->assertStatus(200);
        $filamentEdit->assertSee('Riwayat Setoran Termin Kasda');
    }
}
