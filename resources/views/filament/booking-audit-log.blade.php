@php
    $actionLabels = [
        'nilai_sewa_diubah' => 'Nilai sewa diubah',
        'pengajuan_dibatalkan_petugas' => 'Pengajuan dibatalkan petugas',
        'pembatasan_dicabut' => 'Pembatasan pemohon dicabut',
        'dibuat' => 'Setoran dibuat',
        'diubah' => 'Setoran diubah',
        'dihapus' => 'Setoran dihapus',
        'sahkan_lunas' => 'Setoran disahkan lunas',
        'tolak_bukti' => 'Bukti setoran ditolak',
        'terbitkan_kode' => 'Kode billing diterbitkan',
        'koreksi_nominal' => 'Koreksi nominal setoran',
        'koreksi_skpd' => 'Koreksi SKPD',
        'batalkan_pengesahan' => 'Pengesahan setoran dibatalkan',
        'ekspor_laporan_setoran' => 'Laporan setoran diunduh',
    ];
    $fieldLabels = [
        'nilai_sewa_tahunan' => 'Tarif sewa per tahun',
        'total_nilai_sewa' => 'Total nilai sewa',
        'durasi_sewa_tahun' => 'Durasi (tahun)',
        'skema_pembayaran' => 'Skema pembayaran',
        'kategori_alasan' => 'Kategori alasan',
        'status_sebelumnya' => 'Status sebelumnya',
        'status' => 'Status',
        'nomor_surat_pencabutan' => 'Nomor surat pencabutan',
        'tanggal_surat_pencabutan' => 'Tanggal surat pencabutan',
        'termin_ke' => 'Termin',
        'nominal_kewajiban' => 'Nominal kewajiban',
        'nominal_disetor' => 'Nominal disetor',
        'status_pembayaran' => 'Status',
        'tanggal_bayar' => 'Tanggal bayar',
        'tanggal_jatuh_tempo' => 'Jatuh tempo',
        'id_registrasi_skpd' => 'ID Registrasi SKPD',
        'tanggal_penetapan_skpd' => 'Tanggal penetapan SKPD',
    ];
    $moneyFields = ['nilai_sewa_tahunan', 'total_nilai_sewa', 'nominal_kewajiban', 'nominal_disetor'];
    $show = fn ($field, $value) => is_scalar($value)
        ? (in_array($field, $moneyFields, true) && is_numeric($value) ? 'Rp '.number_format((float) $value, 0, ',', '.') : $value)
        : '-';
@endphp

<div class="space-y-3 text-sm">
    @forelse ($logs as $log)
        <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-semibold">{{ $actionLabels[$log->action] ?? $log->action }}</span>
                <span class="text-xs text-gray-500">
                    {{ $log->created_at?->timezone('Asia/Jakarta')->translatedFormat('d M Y H:i') }} WIB
                    · {{ $log->user?->name ?? 'Sistem' }}
                </span>
            </div>
            @if ($log->reason)
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">Alasan: {{ $log->reason }}</p>
            @endif
            <ul class="mt-2 space-y-0.5 text-xs">
                @foreach (($log->new_values ?? []) as $field => $value)
                    @php $old = ($log->old_values ?? [])[$field] ?? null; @endphp
                    <li>
                        <span class="text-gray-500">{{ $fieldLabels[$field] ?? $field }}:</span>
                        @if (array_key_exists($field, $log->old_values ?? []))
                            <span class="line-through opacity-60">{{ $show($field, $old) }}</span> →
                        @endif
                        <span class="font-medium">{{ $show($field, $value) }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @empty
        <p class="text-gray-500">Belum ada perubahan tercatat.</p>
    @endforelse
</div>
