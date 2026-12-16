@php
    $actionLabels = [
        'dibuat' => 'Dibuat',
        'diubah' => 'Diubah',
        'dihapus' => 'Dihapus',
        'sahkan_lunas' => 'Disahkan lunas',
        'tolak_bukti' => 'Bukti ditolak',
        'terbitkan_kode' => 'Kode billing diterbitkan',
        'koreksi_nominal' => 'Koreksi nominal',
        'koreksi_skpd' => 'Koreksi SKPD',
        'batalkan_pengesahan' => 'Pengesahan dibatalkan',
    ];
    $fieldLabels = [
        'termin_ke' => 'Termin',
        'nominal_kewajiban' => 'Nominal kewajiban',
        'nominal_disetor' => 'Nominal disetor',
        'nomor_sts' => 'Nomor STS',
        'kode_pembayaran' => 'Kode pembayaran',
        'tanggal_bayar' => 'Tanggal bayar',
        'tanggal_jatuh_tempo' => 'Jatuh tempo',
        'file_path' => 'Berkas bukti',
        'status_pembayaran' => 'Status',
        'verified_by' => 'Diverifikasi oleh (ID)',
        'verified_at' => 'Waktu verifikasi',
        'id_registrasi_skpd' => 'ID Registrasi SKPD',
        'tanggal_penetapan_skpd' => 'Tanggal penetapan SKPD',
        'skpd_file_path' => 'Berkas SKPD',
    ];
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
                        @if ($log->old_values)
                            <span class="line-through opacity-60">{{ is_scalar($old) ? $old : '-' }}</span> →
                        @endif
                        <span class="font-medium">{{ is_scalar($value) ? $value : '-' }}</span>
                    </li>
                @endforeach
                @if (! ($log->new_values ?? []) && ($log->old_values ?? []))
                    @foreach ($log->old_values as $field => $value)
                        <li><span class="text-gray-500">{{ $fieldLabels[$field] ?? $field }}:</span> {{ is_scalar($value) ? $value : '-' }}</li>
                    @endforeach
                @endif
            </ul>
        </div>
    @empty
        <p class="text-gray-500">Belum ada perubahan tercatat.</p>
    @endforelse
</div>
