@extends('layouts.app')

@section('title', 'Sewa Saya - Marketplace Pemanfaatan BMD Jabar')

@php
    $rupiah = fn ($value) => $value === null ? 'Belum dicatat petugas' : 'Rp '.number_format((float) $value, 0, ',', '.');
    $statusLabels = \App\Models\AssetPemanfaatan::REPORT_STATUSES;
    $statusClasses = [
        'aktif' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'akan_berakhir' => 'bg-amber-50 text-amber-800 border-amber-300',
        'berakhir' => 'bg-gray-100 text-gray-700 border-gray-200',
    ];
    $paymentClasses = [
        'success' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'warning' => 'bg-amber-50 text-amber-800 border-amber-300',
        'info' => 'bg-sky-50 text-sky-800 border-sky-200',
        'danger' => 'bg-rose-50 text-rose-800 border-rose-200',
        'gray' => 'bg-gray-100 text-gray-700 border-gray-200',
    ];
@endphp

@section('content')
<div class="relative bg-mesh-light text-gray-900 py-12 lg:py-14 border-b border-gray-200/80 overflow-hidden">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
        <nav class="flex items-center gap-2 text-xs text-gray-500 mb-2.5 font-semibold">
            <a href="{{ route('home') }}" class="hover:text-emerald-700 transition">Beranda</a>
            <span class="text-gray-300">/</span>
            <span class="text-emerald-700 font-extrabold">Sewa Saya</span>
        </nav>
        <h1 class="text-2xl sm:text-4xl font-extrabold tracking-tight text-gray-900">Sewa Saya</h1>
        <p class="text-xs sm:text-sm text-gray-600 mt-2 font-normal leading-relaxed max-w-2xl">
            Kontrak sewa Barang Milik Daerah atas nama Anda: masa sewa, nilai sewa sesuai PKS, dan status pembayaran.
            Proses pengajuan yang belum menjadi kontrak ada di <a href="{{ route('booking.my') }}" class="font-bold text-emerald-700 hover:underline">Pengajuan Saya</a>.
        </p>
    </div>
</div>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-10">
    @if($running->isEmpty() && $history->isEmpty())
        <div class="bg-white rounded-3xl p-12 text-center border border-gray-200/90 shadow-sm max-w-xl mx-auto">
            <h2 class="text-lg font-extrabold text-gray-900">Belum ada kontrak sewa</h2>
            <p class="text-sm text-gray-500 mt-2">Kontrak muncul di sini setelah Perjanjian Sewa (PKS) ditandatangani. Pantau prosesnya di Pengajuan Saya.</p>
            <a href="{{ route('booking.my') }}" class="inline-block mt-5 px-5 py-2.5 rounded-full bg-emerald-600 text-white text-xs font-extrabold hover:bg-emerald-700 transition">Buka Pengajuan Saya</a>
        </div>
    @endif

    @foreach([['Sewa Berjalan', $running], ['Riwayat Sewa', $history]] as [$sectionTitle, $sectionItems])
        @if($sectionItems->isNotEmpty())
            <section>
                <h2 class="text-lg font-extrabold text-gray-900 mb-4">{{ $sectionTitle }} <span class="text-sm font-semibold text-gray-400">({{ $sectionItems->count() }})</span></h2>

                <div class="space-y-6">
                    @foreach($sectionItems as $item)
                        @php
                            $lease = $item['lease'];
                            $booking = $lease->booking;
                            $schedule = $item['schedule'];
                        @endphp

                        <article class="bg-white rounded-3xl border border-gray-200/90 shadow-sm overflow-hidden" data-lease-id="{{ $lease->id }}">
                            <div class="p-6 border-b border-gray-100 flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                                <div>
                                    <h3 class="text-base font-extrabold text-gray-900">{{ $lease->asset?->nama_objek }}</h3>
                                    <p class="text-xs text-gray-500 font-medium mt-0.5">
                                        {{ collect([$lease->asset?->kabupaten_kota, $lease->asset?->bentuk_objek])->filter()->implode(' • ') }}
                                    </p>
                                </div>
                                <span class="self-start text-[11px] font-extrabold px-3 py-1 rounded-full border {{ $statusClasses[$item['status']] ?? $statusClasses['aktif'] }}">
                                    {{ $statusLabels[$item['status']] ?? $item['status'] }}
                                </span>
                            </div>

                            @if($item['status'] === 'akan_berakhir')
                                <div class="px-6 py-3 bg-amber-50 border-b border-amber-200 text-xs text-amber-900 font-semibold">
                                    Masa sewa berakhir {{ $item['remaining'] ? '('.$item['remaining'].')' : '' }}. Jika ingin melanjutkan, hubungi UPTD Pengamanan dan Pemanfaatan Aset sebelum masa sewa berakhir.
                                </div>
                            @endif

                            <dl class="p-6 grid sm:grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-4 text-sm">
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Masa Sewa</dt>
                                    <dd class="font-bold text-gray-900">{{ $lease->tanggal_awal?->format('d/m/Y') ?? '—' }} – {{ $lease->tanggal_akhir?->format('d/m/Y') ?? '—' }}</dd>
                                    @if($item['remaining'])
                                        <dd class="text-xs text-gray-500">{{ $item['remaining'] }}</dd>
                                    @endif
                                </div>
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Nilai Sewa per Tahun (PKS)</dt>
                                    <dd class="font-bold text-gray-900" data-field="nilai-tahunan">{{ $rupiah($lease->besaran_sewa_tahunan) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Total Nilai Kontrak</dt>
                                    <dd class="font-bold text-gray-900" data-field="total-kontrak">{{ $rupiah($lease->total_sewa) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Skema Pembayaran</dt>
                                    <dd class="font-bold text-gray-900">{{ $lease->mekanisme_pembayaran ?? '—' }}</dd>
                                    @if(($schedule['factor'] ?? 1) > 1)
                                        <dd class="text-xs text-gray-500" data-field="faktor-penyesuaian">Dibayar per tahun dengan faktor penyesuaian {{ rtrim(rtrim(number_format($schedule['factor'] * 100, 2, ',', '.'), '0'), ',') }}% dari nilai sewa per tahun</dd>
                                    @endif
                                </div>
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Nomor PKS</dt>
                                    <dd class="font-bold text-gray-900">{{ $lease->nomor_perjanjian ?: '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Nomor Keputusan Gubernur</dt>
                                    <dd class="font-bold text-gray-900">{{ $lease->nomor_kepgub ?: '—' }}</dd>
                                </div>
                                @if($booking)
                                    <div class="sm:col-span-2">
                                        <dt class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Objek yang Disewa</dt>
                                        <dd class="font-bold text-gray-900">
                                            {{ $booking->selected_units->isNotEmpty() ? 'Unit '.$booking->unit_names_text : ($booking->luas_diminta ? 'Sebagian: '.rtrim(rtrim(number_format((float) $booking->luas_diminta, 2, ',', '.'), '0'), ',').' m²' : 'Seluruh objek') }}
                                        </dd>
                                        @if($booking->rencana_peruntukan)
                                            <dd class="text-xs text-gray-500">Peruntukan: {{ $booking->rencana_peruntukan }}</dd>
                                        @endif
                                    </div>
                                @endif
                            </dl>

                            <div class="px-6 pb-6">
                                <h4 class="text-sm font-extrabold text-gray-900 mb-2">Jadwal & Status Pembayaran</h4>

                                @if($schedule['managed_by_officer'])
                                    <p class="text-xs text-gray-500 bg-gray-50 border border-gray-200 rounded-2xl p-4" data-field="payments-officer">
                                        Riwayat pembayaran kontrak ini dikelola petugas UPTD. Hubungi petugas untuk informasi pembayaran.
                                    </p>
                                @else
                                    <div class="overflow-x-auto rounded-2xl border border-gray-200">
                                        <table class="min-w-full text-xs" data-field="payments">
                                            <thead class="bg-gray-50 text-gray-500 font-bold uppercase tracking-wider">
                                                <tr>
                                                    <th class="text-left px-4 py-2.5">Pembayaran</th>
                                                    <th class="text-left px-4 py-2.5">Periode</th>
                                                    <th class="text-right px-4 py-2.5">Nominal</th>
                                                    <th class="text-left px-4 py-2.5">Jatuh Tempo</th>
                                                    <th class="text-left px-4 py-2.5">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100">
                                                @foreach($schedule['rows'] as $row)
                                                    <tr>
                                                        <td class="px-4 py-2.5 font-bold text-gray-900">{{ $row['label'] }}</td>
                                                        <td class="px-4 py-2.5 text-gray-600">{{ $row['period'] }}</td>
                                                        <td class="px-4 py-2.5 text-right font-bold text-gray-900">{{ $rupiah($row['nominal']) }}</td>
                                                        <td class="px-4 py-2.5 text-gray-600">{{ $row['due']?->format('d/m/Y') ?? '—' }}</td>
                                                        <td class="px-4 py-2.5">
                                                            <span class="font-extrabold px-2.5 py-0.5 rounded-full border {{ $paymentClasses[$row['color']] ?? $paymentClasses['gray'] }}">{{ $row['status'] }}</span>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @if($schedule['note'])
                                        <p class="text-[11px] text-gray-500 mt-2">{{ $schedule['note'] }}</p>
                                    @endif
                                    <p class="text-[11px] text-gray-400 mt-2">Tanggal jatuh tempo muncul setelah ditetapkan petugas.</p>
                                @endif
                            </div>

                            @if($booking)
                                <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex flex-wrap gap-2">
                                    @if($item['pks'])
                                        <a href="{{ route('booking.documents.download', $item['pks']) }}" class="px-4 py-2 rounded-full bg-white border border-gray-200 text-xs font-extrabold text-gray-800 hover:border-emerald-300 transition">Unduh PKS</a>
                                    @endif
                                    @if($item['kepgub'])
                                        <a href="{{ route('booking.documents.download', $item['kepgub']) }}" class="px-4 py-2 rounded-full bg-white border border-gray-200 text-xs font-extrabold text-gray-800 hover:border-emerald-300 transition">Unduh Keputusan Gubernur</a>
                                    @endif
                                    <a href="{{ route('booking.status', $booking->kode_booking) }}" class="px-4 py-2 rounded-full bg-emerald-600 text-white text-xs font-extrabold hover:bg-emerald-700 transition">Status & Pembayaran ({{ $booking->kode_booking }})</a>
                                </div>
                            @endif
                        </article>
                    @endforeach
                </div>
            </section>
        @endif
    @endforeach
</div>
@endsection
