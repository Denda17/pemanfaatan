<?php

namespace App\Http\Controllers;

use App\Models\AssetPemanfaatan;
use App\Models\BookingDocument;
use App\Services\LeasePaymentSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * "Sewa Saya": kontrak sewa milik penyewa yang sedang berjalan maupun yang sudah berakhir.
 * Hanya kontrak milik pengguna yang login yang pernah dimuat, sehingga tidak ada rute detail untuk disalahgunakan.
 */
class LeaseController extends Controller
{
    public function index(LeasePaymentSchedule $schedule): View
    {
        $user = Auth::user();

        $items = AssetPemanfaatan::query()
            ->visibleTo($user)
            ->where(fn ($q) => $q->whereNull('kategori_status')->orWhere('kategori_status', '!=', 'dalam_proses'))
            ->with(['asset', 'booking.documents.requirement', 'booking.payments'])
            ->orderByDesc('tanggal_awal')
            ->get()
            ->map(fn (AssetPemanfaatan $lease): array => [
                'lease' => $lease,
                'status' => $lease->status_laporan,
                'remaining' => $this->remainingText($lease),
                'schedule' => $schedule->for($lease),
                'pks' => $this->downloadableDocument($lease, 'REQ_PERJANJIAN_SEWA'),
                'kepgub' => $this->downloadableDocument($lease, 'REQ_KEPUTUSAN_GUBERNUR'),
            ]);

        return view('pages.my-leases', [
            'user' => $user,
            'running' => $items->filter(fn (array $item): bool => $item['status'] !== 'berakhir')->values(),
            'history' => $items->filter(fn (array $item): bool => $item['status'] === 'berakhir')->values(),
        ]);
    }

    private function remainingText(AssetPemanfaatan $lease): ?string
    {
        if (! $lease->tanggal_akhir) {
            return null;
        }

        $end = $lease->tanggal_akhir->copy()->startOfDay();
        $today = Carbon::today();

        if ($end->lt($today)) {
            return 'Berakhir '.$end->locale('id')->translatedFormat('j F Y');
        }

        return $today->copy()->locale('id')->diffForHumans($end, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2, 'join' => true]).' lagi';
    }

    /**
     * Dokumen terverifikasi terbaru untuk kode persyaratan, bila boleh diunduh pengguna ini (policy dokumen).
     */
    private function downloadableDocument(AssetPemanfaatan $lease, string $requirementCode): ?BookingDocument
    {
        $document = $lease->booking?->documents
            ->filter(fn (BookingDocument $d): bool => $d->requirement?->kode === $requirementCode && $d->status_verifikasi === 'verified')
            ->sort(fn (BookingDocument $a, BookingDocument $b): int => [$b->tanggal_dokumen?->timestamp ?? 0, $b->id] <=> [$a->tanggal_dokumen?->timestamp ?? 0, $a->id])
            ->first();

        return $document && Gate::allows('download', $document) ? $document : null;
    }
}
