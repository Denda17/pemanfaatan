<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetUnit;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingPayment;
use App\Models\BookingRequirement;
use App\Services\DocumentWatermarkService;
use App\Services\SuratPermohonanService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BookingController extends Controller
{
    public function store(Request $request, string $slug)
    {
        $asset = Asset::where('slug', $slug)->firstOrFail();
        $user = Auth::user();

        if ($asset->status_ketersediaan === 'tersewa') {
            return back()->with('error', 'Maaf, aset ini sedang dalam masa sewa aktif.');
        }

        // Handle unit validation jika aset bertipe multi-unit
        $unitIds = [];
        $validUnits = collect();
        if ($asset->isMultiUnit()) {
            $rawUnits = $request->input('selected_units', []);
            if (! is_array($rawUnits) && ! empty($rawUnits)) {
                $rawUnits = explode(',', (string) $rawUnits);
            }
            if (empty($rawUnits) && $request->filled('asset_unit_id')) {
                $rawUnits = [(int) $request->input('asset_unit_id')];
            }

            $unitIds = array_values(array_filter(array_map('intval', (array) $rawUnits)));

            if (empty($unitIds)) {
                return back()->withInput()->with('error', 'Silakan pilih minimal 1 unit ruko pada denah atau daftar unit sebelum mengirimkan permohonan.');
            }

            $validUnits = AssetUnit::where('asset_id', $asset->id)
                ->whereIn('id', $unitIds)
                ->get();

            if ($validUnits->isEmpty()) {
                return back()->withInput()->with('error', 'Unit ruko yang dipilih tidak valid.');
            }
        }

        if ($availabilityError = $this->bookingAvailabilityError($asset, $validUnits)) {
            return back()->withInput()->with('error', $availabilityError);
        }

        // Cek anti-spam: 1 akun pemohon hanya boleh memiliki 1 pengajuan aktif per aset (atau per unit jika multi-unit)
        if ($existingBooking = $this->findExistingActiveBooking($asset, $unitIds, $user, $request->input('email'))) {
            return back()->with('error', $this->duplicateBookingMessage($existingBooking));
        }

        $validated = $request->validate([
            'tipe_pemohon' => 'required|in:perorangan,badan_usaha',
            'nama_pemohon' => 'required|string|max:255',
            'nomor_whatsapp' => 'required|string|min:9|max:20',
            'nik_atau_nib' => 'nullable|string|max:100',
            'nama_instansi' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf(fn () => $request->input('tipe_pemohon') === 'badan_usaha'),
            ],
            'jabatan_pemohon' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:255',
            'rencana_peruntukan' => 'required|string|max:1000',
            'luas_diminta' => $asset->acceptsPartialLease()
                ? [
                    'nullable',
                    'numeric',
                    'min:1',
                    'max:'.$asset->remainingArea(),
                    Rule::requiredIf(fn () => $asset->committedArea() > 0),
                ]
                : ['prohibited'],
            'keterangan_lokasi_sebagian' => $asset->acceptsPartialLease()
                ? ['nullable', 'string', 'max:1000', Rule::requiredIf(fn () => $request->filled('luas_diminta'))]
                : ['prohibited'],
            'durasi_sewa_tahun' => 'required|integer|min:1|max:10',
            'skema_pembayaran' => 'required|in:sekaligus,bertahap',
            'proposal_bisnis' => [
                'nullable',
                Rule::requiredIf(fn () => (int) $request->input('durasi_sewa_tahun') > 5),
                'file',
                'mimes:pdf,doc,docx',
                'max:20480',
            ],
        ], [
            'tipe_pemohon.required' => 'Pilih kategori pemohon sewa (Perorangan atau Badan Usaha).',
            'tipe_pemohon.in' => 'Kategori pemohon tidak valid.',
            'nama_pemohon.required' => 'Nama lengkap pemohon / penanggung jawab wajib diisi.',
            'nama_instansi.required' => 'Nama Badan Usaha / Perusahaan wajib diisi untuk kategori Badan Usaha.',
            'nomor_whatsapp.required' => 'Nomor WhatsApp aktif wajib diisi agar petugas UPTD dapat menghubungi Anda.',
            'rencana_peruntukan.required' => 'Rencana peruntukan / jenis usaha wajib dijelaskan.',
            'luas_diminta.min' => 'Luas yang diminta minimal 1 m².',
            'luas_diminta.required' => 'Sebagian objek ini sudah disewa. Isi luas sewa sebagian yang Anda minta (maksimal sisa luas yang tersedia).',
            'luas_diminta.max' => 'Luas yang diminta tidak boleh melebihi sisa luas objek yang tersedia (:max m²).',
            'luas_diminta.prohibited' => 'Objek ini tidak menerima permohonan sewa sebagian.',
            'keterangan_lokasi_sebagian.required' => 'Jelaskan lokasi atau bagian objek yang ingin Anda sewa.',
            'keterangan_lokasi_sebagian.prohibited' => 'Objek ini tidak menerima permohonan sewa sebagian.',
            'durasi_sewa_tahun.required' => 'Rencana durasi sewa wajib dipilih.',
            'durasi_sewa_tahun.max' => 'Rencana durasi sewa maksimal 10 tahun.',
            'skema_pembayaran.required' => 'Skema pembayaran sewa wajib dipilih.',
            'skema_pembayaran.in' => 'Pilihan skema pembayaran tidak valid.',
            'proposal_bisnis.required' => 'Untuk permohonan sewa dengan durasi lebih dari 5 tahun, Anda wajib melampirkan Dokumen Proposal Bisnis / Feasibility Study.',
            'proposal_bisnis.mimes' => 'Format file proposal bisnis harus berupa dokumen PDF atau DOC/DOCX.',
            'proposal_bisnis.max' => 'Ukuran file proposal bisnis maksimal 20 MB.',
        ]);

        $user = Auth::user();
        $isBadanUsaha = $validated['tipe_pemohon'] === 'badan_usaha';

        $proposalPath = null;
        if ($request->hasFile('proposal_bisnis')) {
            $proposalFile = $request->file('proposal_bisnis');
            $proposalPath = $proposalFile->store('booking-documents', 'local');
        }

        $primaryUnitId = ! empty($unitIds) ? $unitIds[0] : null;
        $proposalOriginalName = $request->hasFile('proposal_bisnis') ? $request->file('proposal_bisnis')->getClientOriginalName() : null;
        $proposalSize = $request->hasFile('proposal_bisnis') ? $request->file('proposal_bisnis')->getSize() : null;
        $proposalMime = $request->hasFile('proposal_bisnis') ? $request->file('proposal_bisnis')->getClientMimeType() : null;

        try {
            $outcome = DB::transaction(function () use ($asset, $unitIds, $user, $request, $validated, $isBadanUsaha, $proposalPath, $primaryUnitId, $proposalOriginalName, $proposalSize, $proposalMime) {
                // Urutan kunci selalu: baris aset terlebih dahulu, lalu unit (terurut) agar tidak terjadi deadlock.
                $lockedAsset = Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
                $lockedUnits = $lockedAsset->isMultiUnit()
                    ? AssetUnit::where('asset_id', $lockedAsset->id)->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get()
                    : collect();

                if ($lockedAsset->isMultiUnit() && $lockedUnits->isEmpty()) {
                    return ['error' => 'Unit ruko yang dipilih tidak valid.'];
                }

                if ($availabilityError = $this->bookingAvailabilityError($lockedAsset, $lockedUnits)) {
                    return ['error' => $availabilityError];
                }

                if ($existingBooking = $this->findExistingActiveBooking($lockedAsset, $unitIds, $user, $request->input('email'))) {
                    return ['error' => $this->duplicateBookingMessage($existingBooking)];
                }

                if ($areaError = $this->requestedAreaError($lockedAsset, $validated['luas_diminta'] ?? null)) {
                    return ['error' => $areaError];
                }

                $booking = Booking::createWithUniqueCode([
                    'asset_id' => $lockedAsset->id,
                    'asset_unit_id' => $primaryUnitId,
                    'selected_unit_ids' => ! empty($unitIds) ? $unitIds : null,
                    'user_id' => $user?->id,
                    'tipe_pemohon' => $validated['tipe_pemohon'],
                    'nama_pemohon' => $validated['nama_pemohon'],
                    'nik_atau_nib' => $validated['nik_atau_nib'] ?? ($user?->nik ?? $user?->nib),
                    'nama_instansi' => $isBadanUsaha ? $validated['nama_instansi'] : 'Perorangan',
                    'jabatan_pemohon' => $isBadanUsaha ? ($validated['jabatan_pemohon'] ?? 'Pimpinan / Penanggung Jawab') : 'Pemohon Perseorangan',
                    'nomor_whatsapp' => $validated['nomor_whatsapp'],
                    'email' => $validated['email'] ?? $user?->email,
                    'rencana_peruntukan' => $validated['rencana_peruntukan'],
                    'luas_diminta' => $lockedAsset->acceptsPartialLease() ? ($validated['luas_diminta'] ?? null) : null,
                    'keterangan_lokasi_sebagian' => $lockedAsset->acceptsPartialLease() && filled($validated['luas_diminta'] ?? null) ? $validated['keterangan_lokasi_sebagian'] : null,
                    'durasi_sewa_tahun' => (int) $validated['durasi_sewa_tahun'],
                    'skema_pembayaran' => $validated['skema_pembayaran'],
                    'proposal_bisnis_path' => $proposalPath,
                    'status' => 'pending',
                    'tanggal_booking' => now(),
                ]);

                if ($proposalPath) {
                    $proposalReq = BookingRequirement::where('kode', 'REQ_PROPOSAL')->first();
                    if ($proposalReq) {
                        BookingDocument::create([
                            'booking_id' => $booking->id,
                            'booking_requirement_id' => $proposalReq->id,
                            'nomor_dokumen' => 'PROP/'.$booking->kode_booking,
                            'tanggal_dokumen' => now(),
                            'file_path' => $proposalPath,
                            'file_name' => $proposalOriginalName,
                            'file_size' => $proposalSize,
                            'file_type' => $proposalMime,
                            'status_verifikasi' => 'pending',
                            'catatan' => 'Diunggah mandiri oleh pemohon saat pengajuan sewa > 5 tahun',
                        ]);
                    }
                }

                // Jalankan countdown 5 hari kerja pada baris yang sudah terkunci
                if ($lockedAsset->isMultiUnit()) {
                    foreach ($lockedUnits as $lockedUnit) {
                        if ($lockedUnit->status_ketersediaan === 'tersedia' || ! $lockedUnit->booking_deadline_at) {
                            $lockedUnit->startBookingCountdown();
                        }
                    }
                } elseif ($lockedAsset->status_ketersediaan === 'tersedia' || ! $lockedAsset->booking_deadline_at) {
                    // Peminat pertama pada aset reguler: tetapkan deadline penutupan (5 hari kerja s.d. 23:59 WIB)
                    $openedAt = now();
                    $lockedAsset->update([
                        'status_ketersediaan' => 'proses_booking',
                        'booking_opened_at' => $lockedAsset->booking_opened_at ?? $openedAt,
                        'booking_deadline_at' => Asset::calculateBookingDeadline($openedAt),
                    ]);
                }

                return ['booking' => $booking];
            }, 3);
        } catch (\Throwable $e) {
            if ($proposalPath) {
                Storage::disk('local')->delete($proposalPath);
            }

            throw $e;
        }

        if (isset($outcome['error'])) {
            if ($proposalPath) {
                Storage::disk('local')->delete($proposalPath);
            }

            return back()->withInput()->with('error', $outcome['error']);
        }

        $booking = $outcome['booking'];

        return redirect()->route('booking.status', $booking->kode_booking)
            ->with('success', "Permohonan booking berhasil dikirim! Kode Booking Anda adalah {$booking->kode_booking}. Silakan lengkapi berkas persyaratan pada halaman status; petugas UPTD Pengamanan dan Pemanfaatan Aset akan memverifikasinya.");
    }

    /**
     * Alasan permohonan tidak dapat diterima (aset/unit tersewa atau jendela minat ditutup), atau null jika terbuka.
     *
     * @param  Collection<int, AssetUnit>  $units
     */
    /**
     * Periksa ulang luas yang diminta terhadap sisa luas pada baris aset yang sudah terkunci,
     * karena validasi awal berjalan sebelum kunci diambil.
     */
    private function requestedAreaError(Asset $lockedAsset, mixed $requestedArea): ?string
    {
        if (! $lockedAsset->acceptsPartialLease()) {
            return null;
        }

        $remaining = $lockedAsset->remainingArea();
        $remainingText = rtrim(rtrim(number_format($remaining, 2, ',', '.'), '0'), ',');

        if (blank($requestedArea)) {
            return $lockedAsset->committedArea() > 0
                ? "Sebagian objek ini sudah disewa. Ajukan sewa sebagian dengan luas maksimal {$remainingText} m²."
                : null;
        }

        return (float) $requestedArea > $remaining + 0.001
            ? "Luas yang diminta melebihi sisa luas objek yang tersedia ({$remainingText} m²)."
            : null;
    }

    private function bookingAvailabilityError(Asset $asset, $units): ?string
    {
        if ($asset->status_ketersediaan === 'tersewa') {
            return 'Maaf, aset ini sedang dalam masa sewa aktif.';
        }

        if ($asset->isMultiUnit()) {
            foreach ($units as $unit) {
                if ($unit->status_ketersediaan === 'tersewa') {
                    return "Unit {$unit->nomor_unit} telah berstatus tersewa aktif.";
                }
                if ($unit->isBookingClosed()) {
                    return "Masa pendaftaran minat untuk Unit {$unit->nomor_unit} telah berakhir.";
                }
            }

            return null;
        }

        if ($asset->isBookingClosed()) {
            return 'Mohon maaf, batas waktu pendaftaran minat (5 hari kerja) untuk aset ini telah ditutup.';
        }

        return null;
    }

    /**
     * @param  array<int, int>  $unitIds
     */
    private function findExistingActiveBooking(Asset $asset, array $unitIds, $user, ?string $inputEmail): ?Booking
    {
        $query = Booking::where('asset_id', $asset->id)
            ->where(function ($q) use ($user, $inputEmail) {
                if ($user) {
                    $q->where('user_id', $user->id)
                        ->orWhere('email', $user->email);
                }
                if (filled($inputEmail)) {
                    $q->orWhere('email', $inputEmail);
                }
            })
            ->leaseNotEnded()
            ->whereNotIn('status', ['rejected', 'expired', 'cancelled']);

        if ($asset->isMultiUnit() && ! empty($unitIds)) {
            $query->where(function ($q) use ($unitIds) {
                $q->whereIn('asset_unit_id', $unitIds);
                foreach ($unitIds as $uid) {
                    $q->orWhereJsonContains('selected_unit_ids', (int) $uid);
                }
            });
        }

        return $query->first();
    }

    /**
     * Pesan penolakan bila dokumen persyaratan ini sudah terverifikasi (atau setoran termin 1 sudah lunas),
     * sehingga pemohon tidak dapat menimpanya. Perbaikan hanya dapat dibuka petugas dengan status Revisi.
     */
    private function verifiedDocumentLockMessage(Booking $booking, BookingRequirement $requirement): ?string
    {
        $existing = BookingDocument::where('booking_id', $booking->id)
            ->where('booking_requirement_id', $requirement->id)
            ->first();

        if ($existing && $existing->status_verifikasi === 'verified') {
            return 'Dokumen "'.$requirement->nama_persyaratan.'" sudah diverifikasi petugas dan tidak dapat diunggah ulang. Hubungi petugas UPTD bila perlu perbaikan.';
        }

        if ($requirement->kode === 'REQ_BUKTI_BAYAR') {
            $termin1Paid = BookingPayment::where('booking_id', $booking->id)
                ->where('termin_ke', 1)
                ->where('status_pembayaran', 'lunas')
                ->exists();

            if ($termin1Paid) {
                return 'Setoran Termin ke-1 sudah dinyatakan lunas dan tidak dapat diunggah ulang.';
            }

            if ($booking->expectedFirstPayment() === null) {
                return 'Nominal pembayaran belum ditetapkan petugas. Bukti setor dapat diunggah setelah petugas UPTD menetapkan nilai sewa dan menginformasikan nominal yang harus dibayar.';
            }
        }

        return null;
    }

    private function duplicateBookingMessage(Booking $existingBooking): string
    {
        return "Anda telah mengajukan minat untuk objek/unit ini dengan Kode Booking {$existingBooking->kode_booking}. Setiap pemohon hanya dapat mengajukan 1 kali (dibatasi 1 permohonan aktif per unit).";
    }

    /**
     * Hapus berkas lama yang telah diganti unggahan baru. Satu berkas bisa dirujuk lebih dari satu baris
     * (dokumen bukti bayar, setoran termin 1, proposal), jadi hanya dihapus bila tak ada lagi yang merujuk.
     *
     * @param  array<int, string|null>  $previousPaths
     */
    private function discardReplacedFiles(array $previousPaths): void
    {
        foreach (array_unique(array_filter($previousPaths)) as $path) {
            $stillReferenced = BookingDocument::where('file_path', $path)->exists()
                || BookingPayment::where(fn ($q) => $q->where('file_path', $path)->orWhere('kode_bayar_file_path', $path))->exists()
                || Booking::where(fn ($q) => $q->where('proposal_bisnis_path', $path)->orWhere('beauty_contest_berita_acara_path', $path))->exists();

            if (! $stillReferenced) {
                Storage::disk('local')->delete($path);
            }
        }
    }

    public function myBookings(Request $request)
    {
        $user = Auth::user();

        $bookings = Booking::where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhere(function ($q) use ($user) {
                    $q->whereNull('user_id')->where('email', $user->email);
                });
        })
            ->with(['asset'])
            ->withCount([
                'documents as revision_documents_count' => fn ($query) => $query->where('status_verifikasi', 'revision'),
            ])
            ->latest('tanggal_booking')
            ->get();

        return view('pages.my-bookings', compact('bookings', 'user'));
    }

    public function tracker(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('booking.my');
        }

        return redirect()->route('login')
            ->with('info', 'Silakan masuk ke akun Anda untuk melihat daftar dan status permohonan sewa aset.');
    }

    public function showStatus(string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)
            ->with(['asset', 'documents.requirement', 'petugasUptd', 'payments.verifier'])
            ->firstOrFail();

        $user = Auth::user();

        // Otorisasi: hanya pemilik permohonan atau admin yang dapat melihat status
        abort_unless($user?->can('view', $booking), 403, 'Anda tidak memiliki hak akses untuk melihat permohonan ini.');

        // Evaluasi tenggat dijalankan terjadwal (bmd:check-booking-deadlines), bukan lewat GET.
        // 6 tahapan proses permohonan pemanfaatan BMD (satu sumber kebenaran: model Booking)
        $steps = $booking->timelineSteps();

        return view('pages.booking-status', compact('booking', 'steps'));
    }

    public function downloadSuratPermohonan(Request $request, string $kode)
    {
        $booking = Booking::with(['user', 'asset'])->where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        // Otorisasi: hanya pemilik booking atau admin
        abort_unless($user?->can('downloadTemplate', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunduh dokumen permohonan ini.');

        // Mode template mentah (dengan perihal disesuaikan jenis aset)
        if ($request->query('mode') === 'raw') {
            $generatedRaw = SuratPermohonanService::generateRaw($booking);

            return $this->downloadGeneratedLetter($generatedRaw, 'DRAFT_Surat_Permohonan_Sewa_BMD_2026.docx');
        }

        // Mode auto-fill (otomatis terisi)
        $generatedFile = SuratPermohonanService::generate($booking);
        $fileName = 'Surat_Permohonan_Sewa_'.preg_replace('/[^A-Za-z0-9_-]/', '_', $booking->kode_booking).'.docx';

        return $this->downloadGeneratedLetter($generatedFile, $fileName);
    }

    /**
     * Kirim surat hasil generate lalu hapus berkas sementaranya: isinya data pemohon dan tidak boleh menumpuk.
     * Hanya berkas di folder sementara yang dihapus; bila generator mengembalikan templat asli, templat dibiarkan.
     */
    private function downloadGeneratedLetter(string $path, string $downloadName): BinaryFileResponse
    {
        $response = response()->download($path, $downloadName);
        $tempDir = realpath(storage_path('app/temp-documents'));

        if ($tempDir && str_starts_with((string) realpath($path), $tempDir.DIRECTORY_SEPARATOR)) {
            $response->deleteFileAfterSend(true);
        }

        return $response;
    }

    public function downloadSuratPernyataan(Request $request, string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        abort_unless($user?->can('downloadTemplate', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunduh template permohonan ini.');

        $templatePath = base_path('docs/data/Template Surat Pernyataan.docx');
        if (! file_exists($templatePath)) {
            abort(404, 'File template surat pernyataan tidak ditemukan di server.');
        }

        return response()->download($templatePath, 'Template_Surat_Pernyataan_Sewa_BMD.docx');
    }

    public function downloadSuratBadanHukum(Request $request, string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        abort_unless($user?->can('downloadTemplate', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunduh template permohonan ini.');

        $templatePath = base_path('docs/data/Template Surat Keterangan Badan Hukum_Usaha.docx');
        if (! file_exists($templatePath)) {
            abort(404, 'File template surat keterangan badan hukum tidak ditemukan di server.');
        }

        return response()->download($templatePath, 'Template_Surat_Keterangan_Badan_Hukum_Usaha.docx');
    }

    public function uploadAllDocuments(Request $request, string $kode)
    {
        $booking = Booking::with(['user', 'asset', 'documents.requirement'])->where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        // Otorisasi
        abort_unless($user?->can('uploadDocuments', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunggah dokumen pada permohonan ini.');

        // Proteksi status selesai / ditolak
        if (in_array($booking->status, ['rejected', 'cancelled'], true)) {
            return back()->with('error', 'Permohonan ini telah ditutup atau tidak aktif.');
        }

        // Proteksi masa tenggang 5 hari kerja
        if ($booking->isExpired()) {
            return back()->with('error', 'Masa tenggang 5 hari kerja untuk melengkapi dokumen persyaratan telah berakhir. Permohonan ini telah kedaluwarsa.');
        }

        $requiredCodes = $booking->getRequiredRequirementCodes();
        $requirements = BookingRequirement::whereIn('kode', $requiredCodes)->get()->keyBy('kode');
        $existingVerifiedDocs = $booking->documents->where('status_verifikasi', 'verified')->keyBy('requirement.kode');

        $rules = [];
        $messages = [];

        foreach ($requiredCodes as $code) {
            // Jika dokumen sudah verified (misal saat perbaikan bertahap), lewati
            if ($existingVerifiedDocs->has($code)) {
                continue;
            }

            $req = $requirements->get($code);
            $nama = $req?->nama_persyaratan ?? $code;

            $rules["documents.{$code}"] = 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:20480';
            $messages["documents.{$code}.required"] = "Dokumen \"{$nama}\" wajib dipilih dan diunggah.";
            $messages["documents.{$code}.file"] = "Berkas \"{$nama}\" harus berupa file valid.";
            $messages["documents.{$code}.mimes"] = "Format berkas \"{$nama}\" harus berupa PDF, JPG, PNG, atau DOC/DOCX.";
            $messages["documents.{$code}.max"] = "Ukuran berkas \"{$nama}\" tidak boleh melebihi 20 MB.";
        }

        $request->validate($rules, $messages);

        $watermarkService = app(DocumentWatermarkService::class);
        $uploadedCount = 0;

        foreach ($rules as $fieldKey => $rule) {
            $code = str_replace('documents.', '', $fieldKey);
            $req = $requirements->get($code);
            if (! $req) {
                continue;
            }

            $file = $request->file("documents.{$code}");
            if (! $file) {
                continue;
            }

            // Watermark pelindungan data pribadi (UU PDP)
            if (in_array($code, ['REQ_KTP', 'REQ_NPWP', 'REQ_NIB'], true)) {
                $watermarkService->applyWatermarkIfImage($file, $booking->kode_booking);
            }

            $path = $file->store('booking-documents', 'local');
            $previousPath = BookingDocument::where('booking_id', $booking->id)
                ->where('booking_requirement_id', $req->id)
                ->value('file_path');

            BookingDocument::updateOrCreate(
                [
                    'booking_id' => $booking->id,
                    'booking_requirement_id' => $req->id,
                ],
                [
                    'nomor_dokumen' => $req->kode.'/'.$booking->kode_booking,
                    'tanggal_dokumen' => now(),
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                    'file_type' => $file->getClientMimeType(),
                    'status_verifikasi' => 'pending',
                    'catatan' => null,
                ]
            );

            if ($code === 'REQ_PROPOSAL') {
                $booking->update(['proposal_bisnis_path' => $path]);
            }

            $this->discardReplacedFiles([$previousPath]);
            $uploadedCount++;
        }

        // Perbarui status booking ke document_review (Verifikasi Berkas) jika sebelumnya pending
        if ($booking->status === 'pending') {
            $booking->update([
                'status' => 'document_review',
            ]);
        }

        if ($uploadedCount > 0) {
            $booking->notifyAdminsDocumentsSubmitted("mengirim {$uploadedCount} berkas persyaratan");
        }

        return redirect()->route('booking.status', $booking->kode_booking)
            ->with('success', "Seluruh ({$uploadedCount}) berkas persyaratan berhasil dikirim secara lengkap satu paket! Tim Verifikator UPTD BPKAD Jawa Barat akan segera menelaah berkas Anda.");
    }

    public function uploadDocument(Request $request, string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        // Otorisasi
        abort_unless($user?->can('uploadDocuments', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunggah dokumen pada permohonan ini.');

        // Proteksi status selesai / ditolak
        if (in_array($booking->status, ['rejected', 'cancelled'], true)) {
            return back()->with('error', 'Permohonan ini telah ditutup atau tidak aktif.');
        }

        // Proteksi masa tenggang 5 hari kerja
        if ($booking->isExpired()) {
            return back()->with('error', 'Masa tenggang 5 hari kerja untuk melengkapi dokumen persyaratan telah berakhir. Permohonan ini telah kedaluwarsa.');
        }

        $validated = $request->validate([
            'booking_requirement_id' => 'required|exists:booking_requirements,id',
            'dokumen_file' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:20480',
        ], [
            'booking_requirement_id.required' => 'Jenis persyaratan dokumen wajib ditentukan.',
            'booking_requirement_id.exists' => 'Jenis persyaratan tidak valid.',
            'dokumen_file.required' => 'File dokumen wajib dipilih.',
            'dokumen_file.mimes' => 'Format file yang diperbolehkan adalah PDF, JPG, PNG, atau DOC/DOCX.',
            'dokumen_file.max' => 'Ukuran file maksimal adalah 20 MB.',
        ]);

        $requirement = BookingRequirement::findOrFail($validated['booking_requirement_id']);

        // Khusus berkas proses administrasi yang diterbitkan oleh admin tidak dapat diunggah pemohon
        if ($requirement->diunggah_oleh === 'admin') {
            abort(403, 'Dokumen "'.$requirement->nama_persyaratan.'" diterbitkan oleh Tim Admin UPTD BPKAD Jawa Barat dan tidak dapat diunggah oleh pemohon.');
        }

        if ($lockedMessage = $this->verifiedDocumentLockMessage($booking, $requirement)) {
            return back()->with('error', $lockedMessage);
        }

        $file = $request->file('dokumen_file');

        // Lindungi dokumen identitas/pribadi (KTP, NPWP, NIB) dengan watermark pelindungan data pribadi (UU PDP)
        if (in_array($requirement->kode, ['REQ_KTP', 'REQ_NPWP', 'REQ_NIB'], true)) {
            app(DocumentWatermarkService::class)->applyWatermarkIfImage($file, $booking->kode_booking);
        }

        // Simpan ke private disk ('local' -> storage/app/private) agar tidak dapat diakses langsung via URL publik
        $path = $file->store('booking-documents', 'local');
        $previousPaths = [
            BookingDocument::where('booking_id', $booking->id)->where('booking_requirement_id', $requirement->id)->value('file_path'),
            $requirement->kode === 'REQ_BUKTI_BAYAR' && $booking->skema_pembayaran === 'bertahap'
                ? BookingPayment::where('booking_id', $booking->id)->where('termin_ke', 1)->value('file_path')
                : null,
        ];

        $previousVerification = BookingDocument::where('booking_id', $booking->id)->where('booking_requirement_id', $requirement->id)->value('status_verifikasi');
        $wasComplete = $booking->getCompletenessStats()['is_complete'];

        $blockedMessage = DB::transaction(function () use ($booking, $requirement, $path, $file) {
            // Kunci baris dokumen lalu cek ulang: admin mungkin baru saja memverifikasinya.
            BookingDocument::where('booking_id', $booking->id)
                ->where('booking_requirement_id', $requirement->id)
                ->lockForUpdate()
                ->first();

            if ($lockedMessage = $this->verifiedDocumentLockMessage($booking, $requirement)) {
                return $lockedMessage;
            }

            BookingDocument::updateOrCreate(
                [
                    'booking_id' => $booking->id,
                    'booking_requirement_id' => $requirement->id,
                ],
                [
                    'nomor_dokumen' => $requirement->kode.'/'.$booking->kode_booking,
                    'tanggal_dokumen' => now(),
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                    'file_type' => $file->getClientMimeType(),
                    'status_verifikasi' => 'pending',
                    'catatan' => null, // reset catatan revisi saat pemohon mengunggah ulang
                ]
            );

            if ($requirement->kode === 'REQ_PROPOSAL') {
                $booking->update(['proposal_bisnis_path' => $path]);
            }

            if ($requirement->kode === 'REQ_BUKTI_BAYAR' && $booking->skema_pembayaran === 'bertahap') {
                BookingPayment::updateOrCreate(
                    [
                        'booking_id' => $booking->id,
                        'termin_ke' => 1,
                    ],
                    [
                        'tahun_ke' => 'Tahun ke-1',
                        'nominal_kewajiban' => $booking->installmentAmount(),
                        'file_path' => $path,
                        'file_name' => $file->getClientOriginalName(),
                        'file_size' => $file->getSize(),
                        'tanggal_bayar' => now(),
                        'status_pembayaran' => 'pending_verifikasi',
                        'catatan' => null,
                    ]
                );
            }

            return null;
        });

        if ($blockedMessage) {
            Storage::disk('local')->delete($path);

            return back()->with('error', $blockedMessage);
        }

        $this->discardReplacedFiles($previousPaths);

        // Bukti bayar termin sudah memberi tahu petugas lewat notifikasi pembayaran.
        $paymentAlreadyNotified = $requirement->kode === 'REQ_BUKTI_BAYAR' && $booking->skema_pembayaran === 'bertahap';
        if (! $paymentAlreadyNotified) {
            if ($previousVerification === 'revision') {
                $booking->notifyAdminsDocumentsSubmitted('mengunggah ulang berkas revisi "'.$requirement->nama_persyaratan.'"');
            } elseif (! $wasComplete && $booking->fresh()->getCompletenessStats()['is_complete']) {
                $booking->notifyAdminsDocumentsSubmitted('melengkapi seluruh berkas persyaratan');
            }
        }

        return back()->with('success', 'Dokumen "'.$requirement->nama_persyaratan.'" berhasil diunggah dan sedang menunggu verifikasi Tim UPTD BPKAD Jabar.');
    }

    public function requestTerminPaymentCode(Request $request, string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        abort_unless($user?->can('requestTerminCode', $booking), 403, 'Anda tidak memiliki hak akses untuk mengajukan kode pembayaran pada permohonan ini.');

        if ($booking->skema_pembayaran !== 'bertahap') {
            return back()->with('error', 'Permintaan kode pembayaran termin hanya berlaku untuk skema pembayaran bertahap.');
        }

        $validated = $request->validate([
            'termin_ke' => 'required|integer|min:2|max:'.max(2, (int) $booking->durasi_sewa_tahun),
        ], [
            'termin_ke.required' => 'Nomor termin sewa wajib ditentukan.',
            'termin_ke.min' => 'Permintaan kode pembayaran hanya untuk termin ke-2 dan seterusnya.',
        ]);

        $terminKe = (int) $validated['termin_ke'];

        $earlyResponse = DB::transaction(function () use ($booking, $terminKe) {
            // Kunci baris booking agar klik ganda tidak membuat/menimpa permintaan secara bersamaan.
            Booking::whereKey($booking->id)->lockForUpdate()->first();

            $existing = BookingPayment::where('booking_id', $booking->id)
                ->where('termin_ke', $terminKe)
                ->first();

            if ($existing && $existing->status_pembayaran === 'lunas') {
                return back()->with('success', "Setoran Termin ke-{$terminKe} sudah diverifikasi lunas.");
            }

            if ($existing && $existing->hasIssuedPaymentCode()) {
                return back()->with('success', "Kode pembayaran Termin ke-{$terminKe} sudah diterbitkan oleh Admin UPTD.");
            }

            BookingPayment::updateOrCreate(
                [
                    'booking_id' => $booking->id,
                    'termin_ke' => $terminKe,
                ],
                [
                    'tahun_ke' => 'Tahun ke-'.$terminKe,
                    'status_pembayaran' => 'kode_diminta',
                    'kode_diminta_at' => now(),
                ]
            );

            return null;
        });

        if ($earlyResponse) {
            return $earlyResponse;
        }

        return back()->with('success', "Permintaan kode pembayaran Termin ke-{$terminKe} berhasil dikirim ke Admin UPTD BPKAD Jabar.");
    }

    public function uploadTerminPayment(Request $request, string $kode)
    {
        $booking = Booking::where('kode_booking', $kode)->firstOrFail();
        $user = Auth::user();

        abort_unless($user?->can('uploadTermin', $booking), 403, 'Anda tidak memiliki hak akses untuk mengunggah setoran termin pada permohonan ini.');

        $validated = $request->validate([
            'termin_ke' => 'required|integer|min:1|max:'.max(1, (int) $booking->durasi_sewa_tahun),
            'nomor_sts' => 'nullable|string|max:100',
            'tanggal_bayar' => 'nullable|date',
            'nominal_disetor' => 'nullable|numeric|min:0',
            'bukti_file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:20480',
        ], [
            'termin_ke.required' => 'Nomor termin sewa wajib ditentukan.',
            'bukti_file.required' => 'File bukti setor Bank BJB wajib dipilih.',
            'bukti_file.mimes' => 'Format file yang diperbolehkan adalah PDF, JPG, atau PNG.',
            'bukti_file.max' => 'Ukuran file maksimal adalah 20 MB.',
        ]);

        $terminKe = (int) $validated['termin_ke'];
        $existingPayment = BookingPayment::where('booking_id', $booking->id)
            ->where('termin_ke', $terminKe)
            ->first();

        if ($existingPayment && $existingPayment->status_pembayaran === 'lunas') {
            return back()->with('error', "Setoran Termin ke-{$terminKe} sudah diverifikasi lunas dan tidak dapat diunggah ulang.");
        }

        if ($terminKe === 1 && ($reqBuktiLocked = BookingRequirement::where('kode', 'REQ_BUKTI_BAYAR')->first())
            && ($lockedMessage = $this->verifiedDocumentLockMessage($booking, $reqBuktiLocked))) {
            return back()->with('error', $lockedMessage);
        }

        if ($terminKe >= 2 && (! $existingPayment || (! $existingPayment->hasIssuedPaymentCode() && ! in_array($existingPayment->status_pembayaran, ['kode_terbit', 'pending_verifikasi', 'ditolak'], true)))) {
            return back()->with('error', "Silakan klik \"Minta Kode Pembayaran\" untuk Termin ke-{$terminKe} dan tunggu Admin UPTD mengunggah kode bayar terlebih dahulu.");
        }

        $file = $request->file('bukti_file');
        // Simpan bukti bayar ke private disk
        $path = $file->store('booking-termin-payments', 'local');
        $previousPaths = [
            $existingPayment?->file_path,
            $terminKe === 1
                ? BookingDocument::where('booking_id', $booking->id)
                    ->whereHas('requirement', fn ($q) => $q->where('kode', 'REQ_BUKTI_BAYAR'))
                    ->value('file_path')
                : null,
        ];

        BookingPayment::updateOrCreate(
            [
                'booking_id' => $booking->id,
                'termin_ke' => $terminKe,
            ],
            array_merge($terminKe === 1 ? ['nominal_kewajiban' => $booking->installmentAmount()] : [], [
                'tahun_ke' => 'Tahun ke-'.$terminKe,
                'nominal_disetor' => $validated['nominal_disetor'] ?? null,
                'nomor_sts' => $validated['nomor_sts'] ?? null,
                'tanggal_bayar' => $validated['tanggal_bayar'] ?? now(),
                'file_path' => $path,
                'file_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'status_pembayaran' => 'pending_verifikasi',
                'catatan' => null,
            ])
        );

        // Jika termin_ke === 1, sinkronkan juga dengan REQ_BUKTI_BAYAR
        if ((int) $validated['termin_ke'] === 1) {
            $reqBukti = BookingRequirement::where('kode', 'REQ_BUKTI_BAYAR')->first();
            if ($reqBukti) {
                BookingDocument::updateOrCreate(
                    [
                        'booking_id' => $booking->id,
                        'booking_requirement_id' => $reqBukti->id,
                    ],
                    [
                        'nomor_dokumen' => $validated['nomor_sts'] ?? ($reqBukti->kode.'/'.$booking->kode_booking),
                        'tanggal_dokumen' => $validated['tanggal_bayar'] ?? now(),
                        'file_path' => $path,
                        'file_name' => $file->getClientOriginalName(),
                        'file_size' => $file->getSize(),
                        'file_type' => $file->getClientMimeType(),
                        'status_verifikasi' => 'pending',
                        'catatan' => null,
                    ]
                );
            }
        }

        $this->discardReplacedFiles($previousPaths);

        return back()->with('success', 'Bukti setor Kasda Termin ke-'.$validated['termin_ke'].' berhasil diunggah! Petugas UPTD BPKAD Jabar akan segera memverifikasi transaksi Anda.');
    }
}
