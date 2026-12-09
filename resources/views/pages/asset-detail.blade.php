@extends('layouts.app')

@section('title', $asset->nama_objek . ' - Pemanfaatan BMD Pemprov Jawa Barat')

@section('content')
<!-- Breadcrumbs Bar (Light & Clean) -->
<div class="bg-white border-b border-gray-200/80 py-3.5">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <nav class="flex items-center gap-2 text-xs text-gray-500 font-semibold">
            <a href="{{ route('home') }}" class="hover:text-emerald-700 transition">Beranda</a>
            <span class="text-gray-300">/</span>
            <a href="{{ route('catalog.index') }}" class="hover:text-emerald-700 transition">Katalog Aset</a>
            <span class="text-gray-300">/</span>
            <a href="{{ route('catalog.index', ['kabupaten_kota' => $asset->kabupaten_kota]) }}" class="hover:text-emerald-700 transition">{{ $asset->kabupaten_kota }}</a>
            <span class="text-gray-300">/</span>
            <span class="text-gray-900 font-extrabold truncate">{{ $asset->nama_objek }}</span>
        </nav>
    </div>
</div>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10">
        
        <!-- Left / Main Column (8 cols) -->
        <div class="lg:col-span-7 xl:col-span-8 space-y-8">
            
            <!-- Asset Title & Status Badges -->
            <div>
                <div class="flex flex-wrap items-center gap-2 mb-3.5">
                    @if($asset->isMultiUnit())
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-50 text-emerald-800 border border-emerald-300">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            Status: Kawasan Multi-Unit ({{ $asset->available_units_count }} dari {{ $asset->total_units_count }} Unit Siap Sewa)
                        </span>
                    @elseif($asset->status_ketersediaan === 'tersedia')
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-50 text-emerald-800 border border-emerald-300">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            Status: Siap Disewa (Tersedia)
                        </span>
                    @elseif($asset->status_ketersediaan === 'proses_booking')
                        @if($asset->isBookingOpen())
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-extrabold bg-amber-50 text-amber-800 border border-amber-300">
                                <span class="w-2 h-2 rounded-full bg-amber-500 animate-ping"></span>
                                <span>Status: Minat Terbuka (</span><span data-countdown-deadline="{{ $asset->booking_deadline_iso }}">Sisa {{ $asset->remaining_booking_time }}</span><span>)</span>
                            </span>
                        @else
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-extrabold bg-slate-100 text-slate-800 border border-slate-300">
                                <span class="w-2 h-2 rounded-full bg-slate-500"></span>
                                Status: Pengajuan Ditutup (Masa Seleksi)
                            </span>
                        @endif
                    @else
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-extrabold bg-gray-100 text-gray-800 border border-gray-300">
                            Status: Tersewa Aktif (Perjanjian Berjalan)
                        </span>
                    @endif

                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-white text-gray-700 border border-gray-200 shadow-2xs">
                        {{ $asset->bentuk_objek }}
                    </span>

                    @if($asset->kode_aset)
                        <span class="text-xs text-gray-500 font-mono bg-gray-100 px-2.5 py-1 rounded-full border border-gray-200">
                            Kode: {{ $asset->kode_aset }}
                        </span>
                    @endif
                </div>

                <h1 class="text-2xl sm:text-4xl font-extrabold text-gray-900 tracking-tight leading-tight">
                    {{ $asset->nama_objek }}
                </h1>
                
                <p class="text-sm text-gray-500 mt-2.5 flex items-start gap-2">
                    <svg class="w-4 h-4 text-emerald-600 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    <span class="font-medium text-gray-700">{{ $asset->alamat ?: ($asset->nama_objek . ', ' . $asset->kabupaten_kota) }}</span>
                </p>
            </div>

            <!-- Interactive Multi-Photo Gallery & Site Plan Frame (Behance Studio Aesthetic) -->
            <div class="bg-white rounded-3xl overflow-hidden shadow-md shadow-gray-200/50 border border-gray-200/90 p-4 sm:p-5">
                
                <!-- Gallery Mode Switcher: Foto Lapangan vs Video Dokumentasi vs Denah Tapak -->
                <div class="flex items-center justify-between pb-3.5 mb-3 border-b border-gray-100 flex-wrap gap-2">
                    <div class="inline-flex p-1 rounded-2xl bg-gray-100/90 border border-gray-200/70 text-xs font-bold gap-1 flex-wrap">
                        <button type="button" id="tab-btn-photos" class="px-3.5 py-1.5 rounded-xl bg-white text-emerald-800 font-extrabold shadow-2xs transition flex items-center gap-1.5">
                            <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <span>Foto Lapangan</span>
                            <span id="gallery-badge-count" class="px-1.5 py-0.5 rounded-full bg-emerald-50 text-[10px] text-emerald-700 font-extrabold">{{ count($asset->gallery_urls) }}</span>
                        </button>

                        @if($asset->hasVideo())
                            <button type="button" id="tab-btn-video" class="px-3.5 py-1.5 rounded-xl text-gray-600 hover:text-gray-900 font-bold transition flex items-center gap-1.5">
                                <svg class="w-4 h-4 text-rose-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                <span>Video Dokumentasi</span>
                                <span class="w-2 h-2 rounded-full bg-rose-500 animate-pulse"></span>
                            </button>
                        @endif

                        @if($asset->hasSitePlan())
                            <button type="button" id="tab-btn-siteplan" class="px-3.5 py-1.5 rounded-xl text-gray-600 hover:text-gray-900 font-bold transition flex items-center gap-1.5">
                                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/></svg>
                                <span>Denah Tapak / Site Plan</span>
                                <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            </button>
                        @endif
                    </div>

                    <!-- Fullscreen Zoom Button -->
                    <button type="button" id="btn-zoom-main" class="px-3 py-1.5 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700 text-xs font-bold border border-gray-200 transition flex items-center gap-1.5" title="Buka Gambar Resolusi Penuh">
                        <svg class="w-3.5 h-3.5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"/></svg>
                        <span>Perbesar</span>
                    </button>
                </div>

                <!-- Main Display Frame (Photo Stage) -->
                <div id="gallery-photo-view">
                    <div class="relative aspect-[16/10] sm:aspect-[2/1] bg-gray-100 rounded-2xl overflow-hidden border border-gray-100">
                        <img id="main-gallery-img" src="{{ $asset->thumbnail_url }}" alt="{{ $asset->nama_objek }}" class="w-full h-full object-cover transition duration-300">
                        
                        <!-- Unit indicator pill (Hidden by default, shown when unit is selected) -->
                        <div id="unit-photo-indicator" class="hidden absolute top-3 left-3 bg-gray-950/85 backdrop-blur-md text-white text-[11px] font-extrabold px-3 py-1.5 rounded-full border border-white/20 flex items-center gap-2 shadow-sm z-10">
                            <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                            <span id="unit-photo-title">Foto Ruko</span>
                            <button type="button" id="btn-reset-complex-photos" class="ml-1 text-[10px] bg-white/20 hover:bg-white/30 px-2 py-0.5 rounded-full text-white font-bold transition">
                                Foto Kawasan
                            </button>
                        </div>

                        <div class="absolute bottom-3 right-3 bg-gray-950/70 backdrop-blur-md text-white text-[10px] font-bold px-2.5 py-1 rounded-full border border-white/20 z-10">
                            <span id="gallery-counter">1</span> / <span id="gallery-total-count">{{ count($asset->gallery_urls) }}</span> Foto
                        </div>
                    </div>

                    <!-- Thumbnail Strip -->
                    <div id="gallery-thumbnails-strip" class="flex items-center gap-2 mt-3 overflow-x-auto pb-1.5 pt-0.5 scrollbar-thin">
                        @foreach($asset->gallery_urls as $idx => $imgUrl)
                            <button type="button" class="gallery-thumb-btn shrink-0 w-16 h-12 sm:w-20 sm:h-14 rounded-xl overflow-hidden border-2 {{ $idx === 0 ? 'border-emerald-600 ring-2 ring-emerald-500/30' : 'border-gray-200 opacity-70 hover:opacity-100' }} transition cursor-pointer relative group" data-img-url="{{ $imgUrl }}" data-index="{{ $idx + 1 }}">
                                <img src="{{ $imgUrl }}" alt="Sudut {{ $idx + 1 }}" class="w-full h-full object-cover">
                                <span class="absolute bottom-0.5 right-0.5 bg-black/60 text-white text-[8px] font-black px-1 rounded">{{ $idx + 1 }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                <!-- Video Display Frame (Hidden by default) -->
                @if($asset->hasVideo())
                    <div id="gallery-video-view" class="hidden">
                        <div class="relative aspect-[16/10] sm:aspect-[2/1] bg-black rounded-2xl overflow-hidden border border-gray-900 flex items-center justify-center">
                            @if($asset->isVideoDirectFile())
                                <video id="asset-video-player" controls playsinline class="w-full h-full object-contain">
                                    <source src="{{ $asset->video_play_url }}">
                                    Browser Anda tidak mendukung pemutar video HTML5.
                                </video>
                            @else
                                <iframe id="asset-video-iframe" src="{{ $asset->video_embed_url }}" class="w-full h-full border-0 rounded-2xl" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                            @endif
                            <div class="absolute top-3 left-3 bg-gray-950/80 backdrop-blur-md text-white text-[10px] font-extrabold px-3 py-1 rounded-full border border-white/20 flex items-center gap-1.5 shadow-xs pointer-events-none">
                                <span class="w-2 h-2 rounded-full bg-rose-500 animate-pulse"></span>
                                <span>Video Peninjauan Lapangan</span>
                            </div>
                        </div>
                        <div class="mt-2.5 flex items-center justify-between text-xs text-gray-500 px-1">
                            <span class="flex items-center gap-1.5 font-bold text-gray-700">
                                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                <span>Video dokumentasi fisik eksisting & kondisi sekitar aset</span>
                            </span>
                            @if($asset->video_url)
                                <a href="{{ $asset->video_url }}" target="_blank" class="text-emerald-700 font-extrabold hover:underline flex items-center gap-1">
                                    <span>Buka Video Asli</span>
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                </a>
                            @endif
                        </div>
                    </div>
                @endif

                <!-- Site Plan Display Frame (Hidden by default) -->
                @if($asset->hasSitePlan())
                    <div id="gallery-siteplan-view" class="hidden">
                        <div class="relative aspect-[16/10] sm:aspect-[2/1] bg-gray-50 rounded-2xl overflow-hidden border border-gray-200 p-2 flex items-center justify-center">
                            <img id="siteplan-img" src="{{ $asset->site_plan_image_url }}" alt="Denah Tapak {{ $asset->nama_objek }}" class="max-w-full max-h-full object-contain">
                            <div class="absolute bottom-3 left-3 bg-white/90 backdrop-blur-md text-gray-800 text-[10px] font-extrabold px-3 py-1 rounded-full border border-gray-200 shadow-2xs">
                                Peta Ukur & Tapak Bidang Tanah BMD
                            </div>
                        </div>
                        <div class="mt-2.5 flex items-center justify-between text-xs text-gray-500 px-1">
                            <span>Format resolusi tinggi denah tanah resmi UPTD</span>
                            <a href="{{ $asset->site_plan_image_url }}" target="_blank" class="text-emerald-700 font-extrabold hover:underline flex items-center gap-1">
                                <span>Unduh / Buka Ukuran Asli</span>
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                            </a>
                        </div>
                    </div>
                @endif

            </div>

            @if($asset->isMultiUnit())
                <!-- Multi-Unit Interactive Cluster / Shophouse Section -->
                <div id="section-multi-unit" class="bg-white rounded-3xl p-6 sm:p-8 shadow-md shadow-gray-200/50 border border-gray-200/90 space-y-6">
                    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-5 border-b border-gray-100">
                        <div>
                            <div class="flex items-center gap-2 mb-1.5 flex-wrap">
                                <span class="px-2.5 py-0.5 rounded-full text-[10.5px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-300">
                                    Aset Kompleks Multi-Unit
                                </span>
                                <span class="px-2.5 py-0.5 rounded-full text-[10.5px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                    <span id="unit-summary-available">{{ $asset->available_units_count }}</span> dari {{ $asset->total_units_count }} Unit Siap Sewa
                                </span>
                            </div>
                            <h2 class="text-lg sm:text-xl font-extrabold text-gray-900 tracking-tight">
                                Pilihan Unit Ruko Komersial & Denah Tapak
                            </h2>
                            @if($asset->showsPriceToPublic())
                                <p class="text-[11px] text-gray-400 mt-1">Tarif per unit: Estimasi, dapat dinegosiasi</p>
                            @endif
                            <p class="text-xs text-gray-500 mt-1">
                                Klik salah satu unit ruko pada denah atau daftar di bawah untuk <strong>melihat foto spesifik unit tersebut</strong> dan mengisi permohonan minat sewa (bisa sewa gandeng / lebih dari 1 unit).
                            </p>
                        </div>

                        <!-- View Switcher: Grid vs Site Plan -->
                        <div class="inline-flex p-1 rounded-2xl bg-gray-100 border border-gray-200 shrink-0 text-xs font-bold gap-1 self-start lg:self-center">
                            <button type="button" id="btn-view-cards" class="px-3.5 py-2 rounded-xl bg-white text-emerald-800 font-extrabold shadow-2xs transition flex items-center gap-1.5 cursor-pointer">
                                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/></svg>
                                <span>Daftar Kartu Unit</span>
                            </button>
                            <button type="button" id="btn-view-siteplan" class="px-3.5 py-2 rounded-xl text-gray-600 hover:text-gray-900 font-bold transition flex items-center gap-1.5 cursor-pointer">
                                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/></svg>
                                <span>Denah Visual Site Plan</span>
                            </button>
                        </div>
                    </div>

                    <!-- Filter Bar & Search Box -->
                    <div class="space-y-3 bg-gray-50/70 p-4 rounded-2xl border border-gray-200/80">
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
                            <!-- Search by Unit Number -->
                            <div class="relative flex-grow max-w-md">
                                <svg class="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                                <input type="text" id="unit-search-input" placeholder="Cari nomor unit / blok (misal: A11, B3, C14)..." class="w-full pl-10 pr-4 py-2 bg-white border border-gray-200 rounded-xl text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 transition">
                            </div>

                            <!-- Toggle Only Available -->
                            <label class="flex items-center gap-2 text-xs font-bold text-gray-700 cursor-pointer select-none shrink-0">
                                <input type="checkbox" id="unit-only-available-check" class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-500 w-4 h-4 cursor-pointer">
                                <span>Hanya Tampilkan Unit Siap Sewa</span>
                            </label>
                        </div>

                        <!-- Zone Filter Pills -->
                        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 pt-0.5 scrollbar-thin text-xs">
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-extrabold transition shrink-0 bg-emerald-700 text-white shadow-2xs" data-zone="all">
                                Semua Unit ({{ $asset->total_units_count }})
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="hook_luar">
                                <span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span>
                                <span>Hook Luar (Rp 90 Jt)</span>
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="premium">
                                <span class="w-2.5 h-2.5 rounded-full bg-purple-500"></span>
                                <span>Premium (Rp 83 Jt)</span>
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="hook_dalam">
                                <span class="w-2.5 h-2.5 rounded-full bg-pink-500"></span>
                                <span>Hook Dalam (Rp 76 Jt)</span>
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="basic">
                                <span class="w-2.5 h-2.5 rounded-full bg-sky-500"></span>
                                <span>Basic (Rp 62.5 Jt)</span>
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="khusus">
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span>
                                <span>Khusus (Rp 42.5 Jt)</span>
                            </button>
                            <button type="button" class="unit-filter-btn px-3 py-1.5 rounded-xl font-bold transition shrink-0 bg-white text-gray-700 border border-gray-200 hover:bg-gray-100 flex items-center gap-1.5" data-zone="amat_khusus">
                                <span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span>
                                <span>Amat Khusus (Rp 40 Jt)</span>
                            </button>
                        </div>
                    </div>

                    <!-- Visual Site Plan View (Tampilan Denah Gambar Interaktif) -->
                    <div id="unit-siteplan-container" class="hidden space-y-4">
                        <div class="relative bg-gray-900 rounded-3xl overflow-hidden border border-gray-800 shadow-md p-3 sm:p-4 text-center">
                            <img src="{{ $asset->site_plan_image_url }}" alt="Site Plan {{ $asset->nama_objek }}" class="max-w-full max-h-[500px] object-contain mx-auto rounded-xl">
                            
                            <div class="mt-3 flex items-center justify-between text-xs text-gray-300 px-2 flex-wrap gap-2">
                                <span class="text-[11px] text-gray-400">Peta Denah Resmi Komplek Banceuy Permai (62 Ruko) &bull; UPTD BPKAD Jabar</span>
                                <a href="{{ $asset->site_plan_image_url }}" target="_blank" class="text-emerald-400 hover:underline font-extrabold flex items-center gap-1 text-xs">
                                    <span>Buka Gambar Ukuran Asli</span>
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                </a>
                            </div>
                        </div>

                        <!-- Quick Cluster Selector Buttons -->
                        <div class="bg-gray-50 p-4 rounded-2xl border border-gray-200/80">
                            <span class="text-xs font-extrabold text-gray-800 block mb-2">Pilih Blok / Koridor Cepat:</span>
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                                <button type="button" class="btn-quick-blok p-2.5 rounded-xl bg-white hover:bg-emerald-50 border border-gray-200 text-left transition font-bold" data-blok="Blok A">
                                    <span class="block text-emerald-800 font-extrabold">Blok A (23 Unit)</span>
                                    <span class="text-[10px] text-gray-500">Jl. ABC & Jl. Banceuy</span>
                                </button>
                                <button type="button" class="btn-quick-blok p-2.5 rounded-xl bg-white hover:bg-emerald-50 border border-gray-200 text-left transition font-bold" data-blok="Blok B">
                                    <span class="block text-emerald-800 font-extrabold">Blok B (16 Unit)</span>
                                    <span class="text-[10px] text-gray-500">Koridor Pusat Komplek</span>
                                </button>
                                <button type="button" class="btn-quick-blok p-2.5 rounded-xl bg-white hover:bg-emerald-50 border border-gray-200 text-left transition font-bold" data-blok="Blok C">
                                    <span class="block text-emerald-800 font-extrabold">Blok C (9 Unit)</span>
                                    <span class="text-[10px] text-gray-500">Koridor Timur Jl. ABC</span>
                                </button>
                                <button type="button" class="btn-quick-blok p-2.5 rounded-xl bg-white hover:bg-emerald-50 border border-gray-200 text-left transition font-bold" data-blok="Blok E">
                                    <span class="block text-emerald-800 font-extrabold">Blok D & E (14 Unit)</span>
                                    <span class="text-[10px] text-gray-500">Koridor Dalam & Parkiran</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Unit Cards Grid View (Default) -->
                    <div id="unit-cards-container" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
                        @foreach($asset->units as $unit)
                            @php
                                $isAvailable = $unit->isAvailable();
                                $isBookingOpen = $unit->isBookingOpen();
                            @endphp
                            <div class="unit-card group relative bg-white rounded-2xl p-4 border-2 transition duration-200 flex flex-col justify-between hover:shadow-md cursor-pointer border-gray-200 hover:border-emerald-300"
                                data-unit-id="{{ $unit->id }}"
                                data-unit-nomor="{{ $unit->nomor_unit }}"
                                data-unit-blok="{{ $unit->blok }}"
                                data-unit-zona="{{ $unit->kategori_zona }}"
                                data-unit-label="{{ $unit->kategori_label }}"
                                @if($asset->showsPriceToPublic()) data-unit-tarif="{{ (float) $unit->tarif_tahunan }}" @endif
                                data-unit-status="{{ $unit->status_ketersediaan }}"
                                data-unit-available="{{ $isAvailable ? '1' : '0' }}"
                                data-unit-booking-open="{{ $isBookingOpen ? '1' : '0' }}"
                                data-unit-photo="{{ $unit->thumbnail_url }}"
                                data-unit-gallery='@json($unit->gallery_urls)'>
                                
                                <div>
                                    <!-- Top Badges -->
                                    <div class="flex items-center justify-between gap-1.5 mb-2">
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold border {{ $unit->badge_color_class }}">
                                            {{ $unit->kategori_label }}
                                        </span>

                                        @if($unit->status_ketersediaan === 'tersedia')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9.5px] font-black bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                                Tersedia
                                            </span>
                                        @elseif($unit->status_ketersediaan === 'proses_booking')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9.5px] font-black bg-amber-50 text-amber-800 border border-amber-300">
                                                <span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-ping"></span>
                                                Minat Terbuka
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9.5px] font-extrabold bg-gray-100 text-gray-500 border border-gray-200">
                                                Tersewa
                                            </span>
                                        @endif
                                    </div>

                                    <!-- Unit Number & Block -->
                                    <div class="flex items-start justify-between gap-2 mb-1">
                                        <div>
                                            <h4 class="text-base font-black text-gray-900 group-hover:text-emerald-700 transition">
                                                Blok {{ $unit->nomor_unit }}
                                            </h4>
                                            <span class="text-[11px] text-gray-400 font-semibold block">{{ $unit->blok }}</span>
                                        </div>

                                        <!-- Unit Photo Thumbnail Mini -->
                                        <div class="w-12 h-9 rounded-lg overflow-hidden bg-gray-100 border border-gray-200 shrink-0">
                                            <img src="{{ $unit->thumbnail_url }}" alt="Ruko {{ $unit->nomor_unit }}" class="w-full h-full object-cover group-hover:scale-105 transition" onerror="this.onerror=null;this.src='{{ $asset->thumbnail_url }}';">
                                        </div>
                                    </div>

                                    <!-- Specs -->
                                    <div class="text-[11px] text-gray-500 mt-2 space-y-0.5">
                                        @if($unit->luas_tanah)
                                            <div>Luas Tanah: <strong class="text-gray-800">{{ $unit->luas_tanah }} m²</strong> / Bangunan: <strong class="text-gray-800">{{ $unit->luas_bangunan }} m²</strong></div>
                                        @endif
                                    </div>
                                </div>

                                <!-- Card Bottom Action Area: Clean 2-Row Layout (No Button Overflow) -->
                                <div class="mt-3.5 pt-3 border-t border-gray-100 space-y-2.5">
                                    @if($asset->showsPriceToPublic())
                                    <div class="flex items-baseline justify-between gap-1">
                                        <span class="text-[10px] text-gray-400 font-bold uppercase tracking-wider">Estimasi Tarif Sewa</span>
                                        <span class="text-xs font-black text-emerald-700 tracking-tight">
                                            Rp {{ number_format($unit->tarif_tahunan, 0, ',', '.') }}<span class="text-[10px] font-normal text-gray-400">/thn</span>
                                        </span>
                                    </div>
                                    @endif

                                    <div class="grid grid-cols-2 gap-2">
                                        <button type="button" class="btn-preview-unit-photo w-full py-2 px-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-[11px] transition flex items-center justify-center gap-1.5 cursor-pointer" title="Lihat foto ruko ini di galeri utama atas" data-unit-id="{{ $unit->id }}">
                                            <svg class="w-3.5 h-3.5 text-gray-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                            <span class="truncate">Lihat Foto</span>
                                        </button>

                                        @if($unit->status_ketersediaan === 'tersewa')
                                            <button type="button" disabled class="w-full py-2 px-2 rounded-xl bg-gray-100 text-gray-400 font-bold text-[11px] cursor-not-allowed text-center truncate">
                                                Tersewa
                                            </button>
                                        @else
                                            <button type="button" class="btn-toggle-select-unit w-full py-2 px-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] transition shadow-2xs flex items-center justify-center gap-1 cursor-pointer truncate" data-unit-id="{{ $unit->id }}">
                                                <span class="btn-label-select truncate">Pilih Ruko</span>
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div id="unit-no-result" class="hidden py-12 text-center text-gray-400 text-xs">
                        Tidak ada unit ruko yang cocok dengan kata kunci atau filter pencarian Anda.
                    </div>
                </div>
            @endif

            <!-- Key Specifications Grid Card -->
            <div class="bg-white rounded-3xl p-6 sm:p-8 shadow-xs border border-gray-200/90">
                <h2 class="text-base font-extrabold text-gray-900 mb-5 pb-3 border-b border-gray-100 flex items-center gap-2">
                    <div class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                    </div>
                    <span>Spesifikasi Fisik Objek BMD</span>
                </h2>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                    <div class="bg-gray-50/80 p-4 rounded-2xl border border-gray-200/70">
                        <span class="text-[11px] text-gray-400 font-bold uppercase tracking-wider block mb-1">Luas Tanah</span>
                        <span class="text-lg font-black text-gray-900">{{ $asset->luas_tanah ? number_format($asset->luas_tanah, 0, ',', '.') . ' m²' : '-' }}</span>
                    </div>

                    <div class="bg-gray-50/80 p-4 rounded-2xl border border-gray-200/70">
                        <span class="text-[11px] text-gray-400 font-bold uppercase tracking-wider block mb-1">Luas Bangunan</span>
                        <span class="text-lg font-black text-gray-900">{{ $asset->luas_bangunan ? number_format($asset->luas_bangunan, 0, ',', '.') . ' m²' : '-' }}</span>
                    </div>

                    <div class="bg-gray-50/80 p-4 rounded-2xl border border-gray-200/70">
                        <span class="text-[11px] text-gray-400 font-bold uppercase tracking-wider block mb-1">Bentuk Objek</span>
                        <span class="text-base font-extrabold text-gray-900">{{ $asset->bentuk_objek }}</span>
                    </div>

                    <div class="bg-gray-50/80 p-4 rounded-2xl border border-gray-200/70">
                        <span class="text-[11px] text-gray-400 font-bold uppercase tracking-wider block mb-1">Wilayah</span>
                        <span class="text-sm font-extrabold text-gray-900 truncate block">{{ $asset->kabupaten_kota }}</span>
                    </div>
                </div>

                @if($asset->peruntukan)
                    <div class="mt-4 p-4 rounded-2xl bg-emerald-50/80 border border-emerald-200/80 text-xs text-emerald-950 flex items-start gap-2.5">
                        <svg class="w-4 h-4 text-emerald-700 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <div>
                            <strong class="font-bold text-emerald-900">Rekomendasi Peruntukan:</strong> {{ $asset->peruntukan }}
                        </div>
                    </div>
                @endif
            </div>

            <!-- Description & Commercial Potential -->
            <div class="bg-white rounded-3xl p-6 sm:p-8 shadow-xs border border-gray-200/90">
                <h2 class="text-base font-extrabold text-gray-900 mb-4 pb-3 border-b border-gray-100">
                    Deskripsi & Potensi Pengembangan
                </h2>
                <div class="text-sm text-gray-600 leading-relaxed space-y-3 font-normal">
                    @if($asset->deskripsi)
                        {!! $asset->deskripsi !!}
                    @else
                        <p>
                            Objek pemanfaatan ini merupakan Barang Milik Daerah (BMD) di bawah pengelolaan Badan Pengelola Keuangan dan Aset Daerah (BPKAD) Provinsi Jawa Barat melalui UPTD Pengamanan dan Pemanfaatan Aset. Berlokasi di wilayah dengan aksesibilitas tinggi dan cocok untuk aktivitas komersial, pergudangan, layanan jasa, maupun kerjasama usaha jangka menengah dan panjang.
                        </p>
                    @endif
                </div>
            </div>

            <!-- Single Asset Leaflet Map -->
            @if($asset->latitude && $asset->longitude)
                <div class="bg-white rounded-3xl p-6 sm:p-8 shadow-xs border border-gray-200/90">
                    <h2 class="text-base font-extrabold text-gray-900 mb-4 flex items-center justify-between">
                        <span class="flex items-center gap-2">
                            <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            <span>Peta Titik Lokasi Aset</span>
                        </span>
                        <span class="text-xs font-mono text-gray-400 font-normal">
                            {{ $asset->latitude }}, {{ $asset->longitude }}
                        </span>
                    </h2>
                    <div id="single-asset-map" class="h-72 w-full rounded-2xl border border-gray-200 overflow-hidden z-10"></div>
                </div>
            @endif

            <!-- Permendagri 7/2024 Document Requirements Checklist (Behance Light Aesthetic) -->
            <div class="bg-emerald-50/70 text-gray-900 rounded-3xl p-6 sm:p-8 shadow-xs border border-emerald-200/80">
                <div class="flex items-center gap-3 mb-4">
                    <div class="w-10 h-10 rounded-2xl bg-emerald-600 text-white flex items-center justify-center shadow-md shadow-emerald-600/20">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    </div>
                    <div>
                        <h3 class="font-extrabold text-sm sm:text-base text-gray-900">Panduan 8 Berkas Persyaratan Sewa</h3>
                        <p class="text-xs text-emerald-800 font-medium flex items-center gap-1.5 flex-wrap">
                            <span>Sesuai Permendagri No. 7 Tahun 2024 & PP No. 28 Tahun 2020</span>
                            <span class="text-emerald-400">&bull;</span>
                            <a href="{{ route('regulasi.index') }}" target="_blank" class="underline font-extrabold hover:text-emerald-950 inline-flex items-center gap-0.5">
                                <span>Unduh Dasar Hukum</span>
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                            </a>
                        </p>
                    </div>
                </div>
                
                <p class="text-xs text-gray-600 leading-relaxed mb-5">
                    Setelah Anda mengirim permohonan minat via form di samping, Petugas UPTD Pengamanan dan Pemanfaatan Aset akan menghubungi dan memfasilitasi penginputan 8 berkas persyaratan sewa ke sistem:
                </p>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div class="flex items-start gap-2.5 bg-white p-3.5 rounded-2xl border border-emerald-200/70 shadow-2xs">
                        <span class="w-6 h-6 rounded-full bg-emerald-100 text-emerald-800 font-extrabold flex items-center justify-center text-[11px] shrink-0">1</span>
                        <span class="text-gray-700 font-medium">Surat Permohonan Sewa resmi kepada Pengelola Barang / Gubernur Jabar</span>
                    </div>
                    <div class="flex items-start gap-2.5 bg-white p-3.5 rounded-2xl border border-emerald-200/70 shadow-2xs">
                        <span class="w-6 h-6 rounded-full bg-emerald-100 text-emerald-800 font-extrabold flex items-center justify-center text-[11px] shrink-0">2</span>
                        <span class="text-gray-700 font-medium">Identitas Pemohon (KTP Perorangan / NIB & NPWP Badan Usaha)</span>
                    </div>
                    <div class="flex items-start gap-2.5 bg-white p-3.5 rounded-2xl border border-emerald-200/70 shadow-2xs">
                        <span class="w-6 h-6 rounded-full bg-emerald-100 text-emerald-800 font-extrabold flex items-center justify-center text-[11px] shrink-0">3</span>
                        <span class="text-gray-700 font-medium">Proposal Usaha & Rencana Pemanfaatan Lokasi (Site Plan)</span>
                    </div>
                    <div class="flex items-start gap-2.5 bg-white p-3.5 rounded-2xl border border-emerald-200/70 shadow-2xs">
                        <span class="w-6 h-6 rounded-full bg-emerald-100 text-emerald-800 font-extrabold flex items-center justify-center text-[11px] shrink-0">4</span>
                        <span class="text-gray-700 font-medium">Surat Pernyataan Kesanggupan Membayar Retribusi Sewa ke Kas Daerah</span>
                    </div>
                </div>
            </div>

        </div>

        <!-- Right Column: Sticky Booking Widget (4 cols) -->
        <div class="lg:col-span-5 xl:col-span-4">
            <div class="sticky top-28 space-y-6">

                <!-- Price Card (Behance High-End Clean Aesthetic) -->
                <div class="bg-gradient-to-br from-emerald-600 via-teal-600 to-emerald-700 text-white rounded-3xl p-6 sm:p-7 shadow-xl shadow-emerald-700/20 border border-emerald-500/30 relative overflow-hidden">
                    @if($asset->showsPriceToPublic())
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-xs uppercase font-extrabold tracking-wider text-emerald-100">Estimasi Tarif Sewa</span>
                        <span class="text-[11px] font-extrabold px-2.5 py-0.5 rounded-full bg-white/20 backdrop-blur-md text-white border border-white/30">Indikatif</span>
                    </div>
                    @endif

                    @if(! $asset->showsPriceToPublic())
                        <div class="text-sm font-bold mt-1 text-white leading-relaxed">
                            Tarif ditetapkan setelah penilaian dan negosiasi
                        </div>
                        <a href="https://wa.me/6281234567890?text=Halo%20Admin%20UPTD%20Pemanfaatan%20Aset%20Jabar,%20saya%20ingin%20menanyakan%20tarif%20sewa%20{{ rawurlencode($asset->nama_objek) }}" target="_blank" rel="noopener noreferrer" class="inline-block mt-3 px-3 py-1.5 rounded-xl bg-white/20 hover:bg-white/30 border border-white/30 text-white font-extrabold text-xs transition">
                            Tanya via WhatsApp
                        </a>
                    @else
                    <div class="text-2xl sm:text-3xl font-black mt-1 tracking-tight text-white">
                        @if($asset->estimasi_tarif_tahunan)
                            Rp {{ number_format($asset->estimasi_tarif_tahunan, 0, ',', '.') }}
                            <span class="text-xs font-normal text-emerald-100 block sm:inline mt-0.5 sm:mt-0">/ Tahun</span>
                            <span class="text-xs font-normal text-emerald-100 block mt-1">Estimasi, dapat dinegosiasi</span>
                        @else
                            Penetapan Nilai Wajar
                            <span class="text-xs font-normal text-emerald-100 block mt-1">Berdasarkan Keputusan Gubernur / KJPP</span>
                        @endif
                    </div>
                    @endif

                    <p class="text-[11px] text-emerald-100/90 mt-3 leading-relaxed border-t border-white/20 pt-3 font-medium">
                        *Nilai sewa definitif ditetapkan dalam Keputusan Gubernur dan Perjanjian Sewa (PKS) berdasarkan formula Permendagri No. 7 Tahun 2024.
                    </p>
                </div>

                <!-- Kalkulator & Simulasi Tarif Sewa Permendagri No. 7/2024 (disembunyikan bila harga tidak ditampilkan) -->
                @if($asset->showsPriceToPublic())
                <div class="bg-white rounded-3xl p-5 sm:p-6 shadow-md shadow-emerald-950/5 border border-emerald-500/25 relative overflow-hidden">
                    <div class="absolute -top-8 -right-8 w-28 h-28 bg-emerald-100/60 rounded-full blur-xl pointer-events-none"></div>

                    <div class="flex items-center justify-between gap-3 mb-4 pb-3 border-b border-gray-100">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-xl bg-emerald-100 text-emerald-800 flex items-center justify-center font-bold shrink-0">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                            </div>
                            <div>
                                <h3 class="text-xs sm:text-sm font-extrabold text-gray-900 leading-tight">Simulasi Tarif Sewa BMD</h3>
                                <p class="text-[10px] text-emerald-700 font-bold uppercase tracking-wider">Permendagri No. 7/2024</p>
                            </div>
                        </div>
                    </div>

                    <!-- Input Durasi Simulasi & Tarif Pokok -->
                    <div class="space-y-4 mb-4">
                        <!-- Jangka Waktu Sewa (Interactive Range Slider + Stepper) -->
                        <div class="bg-gray-50/80 p-3.5 rounded-2xl border border-gray-200/80">
                            <div class="flex items-center justify-between mb-2.5">
                                <div>
                                    <label class="block text-xs font-bold text-gray-800">Durasi Sewa</label>
                                    <span class="text-[10px] text-gray-400 font-medium">Geser untuk simulasi (1 - 10 Tahun)</span>
                                </div>
                                <div class="flex items-center gap-1.5 bg-white border border-gray-200 rounded-xl px-2 py-1 shadow-2xs">
                                    <button type="button" id="btn-stepper-minus" class="w-6 h-6 rounded-lg bg-gray-50 text-gray-700 hover:bg-emerald-600 hover:text-white transition font-black text-xs flex items-center justify-center border border-gray-200 cursor-pointer select-none" title="Kurangi 1 tahun">&minus;</button>
                                    <span id="slider-durasi-display" class="text-xs font-extrabold text-emerald-900 min-w-[55px] text-center">1 Tahun</span>
                                    <button type="button" id="btn-stepper-plus" class="w-6 h-6 rounded-lg bg-gray-50 text-gray-700 hover:bg-emerald-600 hover:text-white transition font-black text-xs flex items-center justify-center border border-gray-200 cursor-pointer select-none" title="Tambah 1 tahun">+</button>
                                </div>
                            </div>
                            
                            <!-- Slider Range Bar -->
                            <div class="relative px-0.5 pt-1 pb-1">
                                <input type="range" id="simulasi-durasi-range" min="1" max="10" step="1" value="1" class="w-full h-2 bg-gray-200 rounded-lg appearance-none cursor-pointer accent-emerald-600 focus:outline-none">
                                <div class="flex justify-between items-center text-[10px] font-bold mt-2 text-gray-400">
                                    <span>1 Thn</span>
                                    <span class="text-amber-700 font-semibold bg-amber-50 px-1.5 py-0.5 rounded border border-amber-200/70">&gt; 5 Thn: Wajib Proposal</span>
                                    <span>10 Thn</span>
                                </div>
                            </div>
                        </div>

                        @if(!$asset->estimasi_tarif_tahunan)
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700 mb-1">
                                Estimasi Nilai Dasar / Tahun (Rp)
                            </label>
                            <input type="number" id="simulasi-tarif-pokok" value="50000000" min="1000000" step="500000" class="w-full px-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-bold text-gray-900 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                            <span class="text-[10px] text-gray-400 block mt-0.5">*Nilai indikatif wajar untuk simulasi pemohon</span>
                        </div>
                        @else
                            <input type="hidden" id="simulasi-tarif-pokok" value="{{ (float) $asset->estimasi_tarif_tahunan }}">
                        @endif
                    </div>

                    <!-- Kotak Hasil Rincian Simulasi -->
                    <div class="bg-gradient-to-br from-emerald-50/80 to-teal-50/50 rounded-2xl p-3.5 border border-emerald-200/70 mb-3 space-y-2">
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-gray-500 font-medium">Tarif Pokok / Thn:</span>
                            <span id="hasil-pokok-tahunan" class="font-bold text-gray-700">Rp 0</span>
                        </div>
                        <div class="flex items-center justify-between text-[11px] pb-1.5 border-b border-emerald-200/60">
                            <span class="text-gray-500 font-medium">Durasi Sewa:</span>
                            <span id="hasil-durasi-pilihan" class="font-bold text-emerald-800">1 Tahun</span>
                        </div>
                        <div class="flex items-baseline justify-between pt-0.5">
                            <div>
                                <span class="block text-[11px] font-bold text-gray-800">Estimasi Tarif Sewa:</span>
                                <span id="hasil-durasi-label" class="text-[9.5px] text-gray-500 font-medium leading-none">Total untuk 1 Tahun</span>
                            </div>
                            <div class="text-right">
                                <span id="hasil-total-sewa" class="text-base sm:text-lg font-black text-emerald-900 tracking-tight">Rp 0</span>
                            </div>
                        </div>
                        <div id="hasil-bertahap-box" class="hidden pt-1.5 border-t border-emerald-200/60 space-y-1 text-[11px]">
                            <div class="flex items-center justify-between">
                                <span class="text-gray-500 font-medium">Bila dibayar bertahap (<span id="hasil-bertahap-faktor">120%</span>):</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-gray-500 font-medium">Per tahun</span>
                                <span id="hasil-bertahap-pertahun" class="font-bold text-gray-800">Rp 0</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-gray-500 font-medium">Total seluruh masa sewa</span>
                                <span id="hasil-bertahap-total" class="font-bold text-gray-800">Rp 0</span>
                            </div>
                        </div>
                        <div id="simulasi-warning-proposal" class="hidden pt-1.5 border-t border-emerald-200/60 text-[10.5px] text-amber-800 font-semibold flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 text-amber-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span>Durasi > 5 tahun wajib melengkapi Proposal Bisnis</span>
                        </div>
                    </div>

                    <p class="text-[10px] text-gray-400 mb-3 leading-snug">Simulasi berdasarkan estimasi; tarif akhir ditetapkan setelah penilaian dan negosiasi.</p>

                    <!-- Tombol Autofill ke Form Booking -->
                    @if($asset->status_ketersediaan === 'tersewa')
                        <button type="button" disabled class="w-full py-2.5 px-3 rounded-xl bg-gray-100 text-gray-400 font-extrabold text-xs border border-gray-200 cursor-not-allowed flex items-center justify-center gap-1.5 opacity-75" title="Aset sedang dalam masa sewa aktif">
                            <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                            <span>Aset Sedang Tersewa Aktif</span>
                        </button>
                    @else
                        <button type="button" id="btn-terapkan-simulasi" class="w-full py-2.5 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs shadow-xs hover:shadow-sm transition flex items-center justify-center gap-1.5 group cursor-pointer active:scale-[0.99]">
                            <svg class="w-4 h-4 text-emerald-200 group-hover:translate-y-0.5 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 14l-7 7m0 0l-7-7m7 7V3"/></svg>
                            <span>Gunakan Hasil Simulasi pada Formulir</span>
                        </button>
                    @endif
                </div>

                @endif

                <!-- Booking Form Card (Clean White Behance Studio Card) -->
                <div id="form-booking" class="bg-white rounded-3xl p-6 sm:p-7 shadow-lg shadow-gray-200/60 border border-gray-200/90">
                    <div class="flex items-center gap-3 mb-5 pb-3 border-b border-gray-100">
                        <div class="w-10 h-10 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                        </div>
                        <div>
                            <h2 class="text-sm font-extrabold text-gray-900">Formulir Booking Minat Sewa</h2>
                            <p class="text-xs text-gray-500 font-medium">Ajukan minat, lalu lengkapi dan pantau verifikasi berkas di portal</p>
                        </div>
                    </div>

                    @if($asset->status_ketersediaan === 'tersewa')
                        <div class="bg-gray-50 p-5 rounded-2xl text-center text-xs text-gray-600 border border-gray-200">
                            <svg class="w-8 h-8 text-gray-400 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                            <strong class="text-gray-900 block mb-1">Objek ini Berstatus Tersewa Aktif</strong>
                            <span>Anda dapat mencari opsi aset lain di katalog yang masih tersedia.</span>
                        </div>
                    @elseif(!Auth::check())
                        <!-- Gatekeeping Card for Unauthenticated Guests -->
                        <div class="bg-emerald-50/50 p-6 rounded-2xl text-center border border-emerald-200/80 shadow-2xs">
                            <div class="w-12 h-12 rounded-2xl bg-emerald-600 text-white flex items-center justify-center mx-auto mb-3 shadow-md shadow-emerald-600/20">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                            </div>
                            <h3 class="text-sm font-extrabold text-gray-900 mb-1">Wajib Masuk Akun Pemohon</h3>
                            <p class="text-xs text-gray-600 leading-relaxed mb-5">
                                Untuk menjamin validitas identitas dan ketertiban proses telaah berkas sewa BMD, Anda wajib memiliki akun terdaftar sebelum dapat mengajukan permohonan minat pada aset ini.
                            </p>
                            
                            <div class="space-y-2.5">
                                <a href="{{ route('login') }}" class="w-full py-3 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 active:scale-[0.98] text-white font-extrabold text-xs shadow-md shadow-emerald-600/20 transition flex items-center justify-center gap-2">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"/></svg>
                                    <span>Masuk ke Akun Anda</span>
                                </a>
                                <a href="{{ route('register') }}" class="w-full py-2.5 px-4 rounded-xl bg-white hover:bg-gray-50 border border-gray-200 text-gray-700 font-extrabold text-xs transition flex items-center justify-center gap-1.5 shadow-2xs">
                                    <span>Belum Punya Akun? Daftar Baru</span>
                                </a>
                            </div>

                            <p class="text-[10px] text-gray-400 mt-4 leading-relaxed">
                                Setelah masuk, formulir pengajuan minat akan terbuka otomatis dengan data profil Anda yang sudah terisi.
                            </p>
                        </div>
                    @else
                        <!-- Form Open for Authenticated Users -->
                        <div class="mb-4 p-3 rounded-2xl bg-emerald-50/70 border border-emerald-200 flex items-center justify-between gap-2.5 text-xs text-emerald-900">
                            <div class="flex items-center gap-2.5 truncate">
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 shrink-0"></span>
                                <div class="truncate">
                                    <span class="font-normal text-emerald-700">Masuk sebagai:</span>
                                    <strong class="font-extrabold text-emerald-950 ml-0.5">{{ Auth::user()->name }}</strong>
                                    <span class="text-emerald-700 text-[11px] block truncate">
                                        {{ Auth::user()->email }} &bull; {{ Auth::user()->phone }}
                                    </span>
                                </div>
                            </div>
                            <span class="inline-flex px-2.5 py-1 rounded-full text-[10px] font-extrabold shrink-0 bg-emerald-100 text-emerald-800 border border-emerald-200">
                                Akun Terverifikasi
                            </span>
                        </div>

                        <form id="form-booking" action="{{ route('booking.store', $asset->slug) }}" method="POST" enctype="multipart/form-data" class="space-y-4">
                            @csrf

                            @if($asset->isMultiUnit())
                                <!-- Multi-Unit Selector Container for Booking -->
                                <div id="booking-unit-selection-box" class="p-4 rounded-2xl bg-emerald-50/70 border border-emerald-200/90 space-y-3">
                                    <div class="flex items-center justify-between">
                                        <label class="block text-xs font-extrabold text-emerald-950 flex items-center gap-1.5">
                                            <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                                            <span>Unit Ruko yang Diajukan <span class="text-rose-500">*</span></span>
                                        </label>
                                        <span id="selected-units-count-badge" class="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-200/80 text-emerald-900 hidden">
                                            0 Unit
                                        </span>
                                    </div>

                                    <!-- Empty state placeholder when 0 units selected -->
                                    <div id="selected-units-empty" class="text-center py-4 px-3 bg-white/80 rounded-xl border border-dashed border-emerald-300">
                                        <svg class="w-7 h-7 text-emerald-400 mx-auto mb-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 15l-2 5L9 9l11 4-5 2zm0 0l5 5M7.188 2.239l.777 2.897M5.136 7.965l-2.898-.777M13.95 4.05l-2.122 2.122m-5.657 5.656l-2.12 2.122"/></svg>
                                        <p class="text-xs font-bold text-gray-800">Belum Ada Unit Ruko Terpilih</p>
                                        <p class="text-[11px] text-gray-500 mt-0.5">Pilih satu atau lebih unit ruko dari daftar / denah di samping kiri untuk mengajukan minat sewa.</p>
                                        <a href="#section-multi-unit" class="inline-block mt-2 px-3 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-extrabold transition">
                                            Pilih Unit di Denah / Daftar
                                        </a>
                                    </div>

                                    <!-- Selected units list pills -->
                                    <div id="selected-units-list" class="space-y-1.5 hidden">
                                        <!-- Populated dynamically via JavaScript -->
                                    </div>

                                    <!-- Hidden inputs container for form submit -->
                                    <div id="selected-units-inputs"></div>

                                    <!-- Total Price Summary for selected units -->
                                    @if($asset->showsPriceToPublic())
                                    <div id="selected-units-summary" class="hidden pt-2.5 border-t border-emerald-200 text-xs flex items-center justify-between font-bold">
                                        <span class="text-gray-600">Total Estimasi Tarif Sewa:</span>
                                        <span id="selected-units-total-price" class="text-sm font-black text-emerald-800">Rp 0</span>
                                    </div>
                                    @endif
                                </div>
                                @error('selected_units')
                                    <p class="text-[11px] text-rose-500 -mt-2">{{ $message }}</p>
                                @enderror
                            @endif

                            <!-- Pemilihan Kategori Pemohon untuk Permohonan Ini -->
                            <div>
                                <label class="block text-xs font-bold text-gray-700 mb-1.5 flex items-center justify-between">
                                    <span>Kategori Pemohon Sewa <span class="text-rose-500">*</span></span>
                                    <span class="text-[10px] text-gray-400">Pilih entitas pengajuan</span>
                                </label>
                                <div class="grid grid-cols-2 gap-2.5">
                                    <label class="relative flex items-center gap-2.5 p-3 rounded-2xl border border-gray-200 bg-gray-50/60 hover:bg-emerald-50/40 hover:border-emerald-300 transition cursor-pointer select-none group has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/60 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500">
                                        <input type="radio" name="tipe_pemohon" value="perorangan" class="text-emerald-600 focus:ring-emerald-500 border-gray-300" {{ old('tipe_pemohon', 'perorangan') === 'perorangan' ? 'checked' : '' }} onchange="updateTipePemohonUI('perorangan')">
                                        <div class="text-xs">
                                            <span class="block font-extrabold text-gray-900 group-has-[:checked]:text-emerald-950">Perorangan</span>
                                            <span class="block text-[10px] text-gray-500 leading-tight">Pribadi / Individu</span>
                                        </div>
                                    </label>
                                    <label class="relative flex items-center gap-2.5 p-3 rounded-2xl border border-gray-200 bg-gray-50/60 hover:bg-emerald-50/40 hover:border-emerald-300 transition cursor-pointer select-none group has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/60 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500">
                                        <input type="radio" name="tipe_pemohon" value="badan_usaha" class="text-emerald-600 focus:ring-emerald-500 border-gray-300" {{ old('tipe_pemohon') === 'badan_usaha' ? 'checked' : '' }} onchange="updateTipePemohonUI('badan_usaha')">
                                        <div class="text-xs">
                                            <span class="block font-extrabold text-gray-900 group-has-[:checked]:text-emerald-950">Badan Usaha</span>
                                            <span class="block text-[10px] text-gray-500 leading-tight">PT / CV / Koperasi</span>
                                        </div>
                                    </label>
                                </div>
                                @error('tipe_pemohon')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Bidang Khusus Badan Usaha (Muncul Real-Time jika memilih Badan Usaha) -->
                            <div id="container-badan-usaha" class="{{ old('tipe_pemohon') === 'badan_usaha' ? '' : 'hidden' }} space-y-3 p-3.5 rounded-2xl bg-blue-50/60 border border-blue-200/80 transition-all">
                                <div>
                                    <label class="block text-xs font-bold text-blue-950 mb-1">
                                        Nama Badan Usaha / Perusahaan <span class="text-rose-500">*</span>
                                    </label>
                                    <input type="text" id="booking_nama_instansi" name="nama_instansi" value="{{ old('nama_instansi') }}" placeholder="Contoh: PT Pasundan Makmur Sejahtera" class="w-full px-3.5 py-2.5 bg-white border border-blue-200 rounded-xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500 transition">
                                    @error('nama_instansi')
                                        <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-blue-950 mb-1">
                                        Jabatan Pemohon dalam Badan Usaha
                                    </label>
                                    <input type="text" id="booking_jabatan_pemohon" name="jabatan_pemohon" value="{{ old('jabatan_pemohon') }}" placeholder="Contoh: Direktur Utama / Kuasa Direksi" class="w-full px-3.5 py-2.5 bg-white border border-blue-200 rounded-xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500 transition">
                                </div>
                            </div>

                            <!-- Nama Pemohon -->
                            <div>
                                <label id="label-nama-pemohon" class="block text-xs font-bold text-gray-700 mb-1">
                                    <span>{{ old('tipe_pemohon') === 'badan_usaha' ? 'Nama Penanggung Jawab / Direktur' : 'Nama Lengkap Pemohon' }}</span> <span class="text-rose-500">*</span>
                                </label>
                                <input type="text" id="input_nama_pemohon" name="nama_pemohon" value="{{ old('nama_pemohon', Auth::user()?->name) }}" required placeholder="{{ old('tipe_pemohon') === 'badan_usaha' ? 'Contoh: Ahmad Subagja (Direktur Utama)' : 'Contoh: Dedi Koswara' }}" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                @error('nama_pemohon')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Nomor WhatsApp Aktif -->
                            <div>
                                <label class="block text-xs font-bold text-gray-700 mb-1">
                                    Nomor WhatsApp Aktif <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-emerald-700 font-bold text-xs">
                                        WA
                                    </div>
                                    <input type="tel" name="nomor_whatsapp" value="{{ old('nomor_whatsapp', Auth::user()?->phone) }}" required placeholder="081234567890" class="w-full pl-11 pr-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                </div>
                                <p class="text-[10px] text-gray-500 mt-1 font-medium">Nomor WA aktif digunakan sebagai kontak pemohon.</p>
                                @error('nomor_whatsapp')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Alamat Email (Wajib / Opsional) -->
                            <div>
                                <label class="block text-xs font-bold text-gray-700 mb-1">
                                    Alamat Email Resmi <span class="text-gray-400 font-normal text-[10px]">(untuk notifikasi progres)</span>
                                </label>
                                <input type="email" name="email" value="{{ old('email', Auth::user()?->email) }}" placeholder="nama@domain.com" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                @error('email')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Identitas Pemohon (wajib; dipakai verifikasi identitas) -->
                            @php
                                $isBadanUsahaOld = old('tipe_pemohon') === 'badan_usaha';
                            @endphp
                            <div id="container-identitas-perorangan" class="space-y-2.5 {{ $isBadanUsahaOld ? 'hidden' : '' }}">
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">NIK Pemohon (KTP) <span class="text-rose-500">*</span></label>
                                        <input type="text" id="input_nik" name="nik" value="{{ old('nik', Auth::user()?->nik) }}" placeholder="16 digit NIK" inputmode="numeric" autocomplete="off" maxlength="25" {{ $isBadanUsahaOld ? 'disabled' : '' }} required class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                        @error('nik')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                            </div>
                            <div id="container-identitas-badan-usaha" class="space-y-2.5 {{ $isBadanUsahaOld ? '' : 'hidden' }}">
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">NIB Perusahaan <span class="text-rose-500">*</span></label>
                                        <input type="text" id="input_nib" name="nib" value="{{ old('nib', Auth::user()?->nib) }}" placeholder="13 digit NIB" inputmode="numeric" autocomplete="off" maxlength="25" {{ $isBadanUsahaOld ? '' : 'disabled' }} required class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                        @error('nib')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">NPWP Perusahaan <span class="text-rose-500">*</span></label>
                                        <input type="text" id="input_npwp" name="npwp" value="{{ old('npwp', Auth::user()?->npwp) }}" placeholder="15 atau 16 digit NPWP" inputmode="numeric" autocomplete="off" maxlength="30" {{ $isBadanUsahaOld ? '' : 'disabled' }} required class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                        @error('npwp')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">NIK Penanggung Jawab <span class="text-rose-500">*</span></label>
                                        <input type="text" id="input_nik_pj" name="nik_penanggung_jawab" value="{{ old('nik_penanggung_jawab', null) }}" placeholder="16 digit NIK" inputmode="numeric" autocomplete="off" maxlength="25" {{ $isBadanUsahaOld ? '' : 'disabled' }} required class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                                        @error('nik_penanggung_jawab')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                            </div>
                            <p class="text-[10px] text-gray-400 -mt-1">Nomor dipakai untuk verifikasi identitas dan dilindungi sesuai UU PDP. Titik, spasi, atau strip akan diabaikan.</p>

                            <!-- Durasi -->
                            <div class="grid grid-cols-1 gap-2.5">
                                <div>
                                    <label class="block text-xs font-bold text-gray-700 mb-1 flex items-center justify-between">
                                        <span>Durasi Sewa <span class="text-rose-500">*</span></span>
                                    </label>
                                    <select id="booking_durasi_sewa_tahun" name="durasi_sewa_tahun" required class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition cursor-pointer">
                                        @for($i = 1; $i <= 10; $i++)
                                            <option value="{{ $i }}" {{ old('durasi_sewa_tahun', '1') == (string) $i ? 'selected' : '' }}>
                                                {{ $i }} Tahun {{ $i > 5 ? '(Wajib Proposal Bisnis)' : '' }}
                                            </option>
                                        @endfor
                                    </select>
                                    @error('durasi_sewa_tahun')
                                        <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>

                            <!-- Lampiran Dokumen Proposal Bisnis (Muncul Otomatis & Wajib Jika Durasi Sewa > 5 Tahun) -->
                            <div id="container-proposal-bisnis" class="p-4 rounded-2xl border transition-all duration-300 bg-amber-50/70 border-amber-200 hidden">
                                <div class="flex items-start gap-2.5 mb-2.5">
                                    <div class="w-6 h-6 rounded-lg bg-amber-500 text-white flex items-center justify-center shrink-0 mt-0.5 shadow-2xs">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-extrabold text-amber-950">
                                            Dokumen Proposal Bisnis <span class="text-rose-600">*</span>
                                        </label>
                                        <p class="text-[11px] text-amber-800 leading-relaxed mt-0.5">
                                            Durasi sewa lebih dari 5 tahun diwajibkan melengkapi Proposal Bisnis / Rencana Usaha jangka panjang.
                                        </p>
                                    </div>
                                </div>

                                <div class="mt-2">
                                    <input type="file" name="proposal_bisnis" id="input_proposal_bisnis" accept=".pdf,.doc,.docx" class="w-full text-xs text-gray-700 file:mr-3 file:py-2 file:px-3.5 file:rounded-xl file:border-0 file:text-xs file:font-extrabold file:bg-amber-600 file:text-white hover:file:bg-amber-700 file:cursor-pointer file:transition cursor-pointer bg-white p-2 rounded-xl border border-amber-300 focus:outline-none">
                                    <div class="flex items-center justify-between text-[10px] text-amber-700 mt-1.5 px-0.5">
                                        <span>Format: PDF, DOC, DOCX</span>
                                        <span>Maks. 20 MB</span>
                                    </div>
                                </div>
                                @error('proposal_bisnis')
                                    <p class="text-[11px] text-rose-600 font-semibold mt-1.5">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Pilihan Skema Pembayaran -->
                            <div>
                                <label class="block text-xs font-bold text-gray-700 mb-1.5 flex items-center justify-between">
                                    <span>Skema Pembayaran <span class="text-rose-500">*</span></span>
                                    <span class="text-[10px] text-gray-400">Pilih skema pembayaran sewa</span>
                                </label>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                    <label class="relative flex items-start gap-3 p-3 rounded-2xl border border-gray-200 bg-gray-50/60 hover:bg-emerald-50/40 hover:border-emerald-300 transition cursor-pointer select-none group has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/60 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500">
                                        <input type="radio" name="skema_pembayaran" value="sekaligus" class="mt-0.5 text-emerald-600 focus:ring-emerald-500 border-gray-300" {{ old('skema_pembayaran', 'sekaligus') === 'sekaligus' ? 'checked' : '' }}>
                                        <div class="text-xs">
                                            <span class="block font-extrabold text-gray-900 group-has-[:checked]:text-emerald-950">Dibayar Full Sekaligus</span>
                                            <span class="block text-[11px] text-gray-500 leading-tight mt-0.5">Pelunasan 100% di awal periode sewa sebelum tanda tangan PKS</span>
                                        </div>
                                    </label>
                                    <label class="relative flex items-start gap-3 p-3 rounded-2xl border border-gray-200 bg-gray-50/60 hover:bg-emerald-50/40 hover:border-emerald-300 transition cursor-pointer select-none group has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/60 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500">
                                        <input type="radio" name="skema_pembayaran" value="bertahap" class="mt-0.5 text-emerald-600 focus:ring-emerald-500 border-gray-300" {{ old('skema_pembayaran') === 'bertahap' ? 'checked' : '' }}>
                                        <div class="text-xs">
                                            <span class="block font-extrabold text-gray-900 group-has-[:checked]:text-emerald-950">Pembayaran Bertahap</span>
                                            <span class="block text-[11px] text-gray-500 leading-tight mt-0.5">Pembayaran termin tahunan sebelum masa sewa berjalan tiap tahunnya</span>
                                        </div>
                                    </label>
                                </div>
                                <p class="text-[11px] text-gray-500 leading-tight mt-2">
                                    Pembayaran bertahap memakai faktor penyesuaian sewa terhadap tarif per tahun: sewa 2 tahun 120%, naik 5% tiap tambahan tahun, hingga 160% untuk sewa 10 tahun (sewa 1 tahun tetap 100%). Pembayaran sekaligus untuk seluruh jangka waktu 100%.
                                </p>
                                @error('skema_pembayaran')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            @if($asset->acceptsPartialLease())
                                <!-- Sewa Sebagian (hanya untuk aset yang ditandai admin) -->
                                <div class="p-4 bg-emerald-50/60 border border-emerald-200 rounded-2xl space-y-3">
                                    <div>
                                        <p class="text-xs font-extrabold text-emerald-800">Sewa Sebagian Objek @if($asset->committedArea() == 0)(opsional)@endif</p>
                                        <p class="text-[11px] text-emerald-700 mt-0.5 leading-relaxed">Objek ini dapat disewa sebagian. @if($asset->committedArea() > 0) Sebagian objek sudah disewa; sisa luas yang dapat diajukan <strong>{{ rtrim(rtrim(number_format($asset->remainingArea(), 2, ',', '.'), '0'), ',') }} m²</strong> dari {{ rtrim(rtrim(number_format($asset->maxPartialArea(), 2, ',', '.'), '0'), ',') }} m². @else Kosongkan bila Anda ingin menyewa keseluruhan. @endif Luas yang disetujui dan tarifnya ditetapkan petugas UPTD setelah penilaian.</p>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">Luas yang Diminta (m²)</label>
                                        <input type="number" step="0.01" min="1" max="{{ $asset->remainingArea() }}" @if($asset->committedArea() > 0) required @endif name="luas_diminta" value="{{ old('luas_diminta') }}" placeholder="Maksimal {{ rtrim(rtrim(number_format($asset->remainingArea(), 2, '.', ''), '0'), '.') }} m²" class="w-full px-3.5 py-2.5 bg-white border border-emerald-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 transition">
                                        @error('luas_diminta')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-gray-700 mb-1">Keterangan Lokasi Bagian yang Diminta</label>
                                        <textarea name="keterangan_lokasi_sebagian" rows="2" placeholder="Contoh: sisi depan menghadap jalan raya, sebelah utara pagar..." class="w-full px-3.5 py-2.5 bg-white border border-emerald-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 transition">{{ old('keterangan_lokasi_sebagian') }}</textarea>
                                        @error('keterangan_lokasi_sebagian')
                                            <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                            @endif

                            <!-- Rencana Peruntukan Usaha -->
                            <div>
                                <label class="block text-xs font-bold text-gray-700 mb-1">
                                    Rencana Peruntukan Usaha <span class="text-rose-500">*</span>
                                </label>
                                <textarea id="booking_rencana_peruntukan" name="rencana_peruntukan" required rows="3" placeholder="Contoh: Kafe kuliner, depo logistik, klinik, mini market, kantor cabang..." class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">{{ old('rencana_peruntukan') }}</textarea>
                                @error('rencana_peruntukan')
                                    <p class="text-[11px] text-rose-500 mt-1">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Tombol Kirim -->
                            <button type="submit" class="w-full py-3.5 px-4 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs sm:text-sm shadow-md shadow-emerald-600/25 hover:shadow-lg transition active:scale-[0.99] flex items-center justify-center gap-2">
                                <span>Ajukan Minat Sewa Sekarang</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                            </button>

                            <p class="text-[10px] text-gray-400 text-center leading-normal">
                                Data Anda dilindungi dan hanya digunakan oleh Petugas UPTD Pengamanan dan Pemanfaatan Aset untuk verifikasi sewa.
                            </p>
                        </form>
                    @endif
                </div>

                <!-- Related Assets Card -->
                @if($relatedAssets->isNotEmpty())
                    <div class="bg-white rounded-3xl p-6 shadow-xs border border-gray-200/90">
                        <h3 class="text-xs font-bold text-gray-800 uppercase tracking-wider mb-4 flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                            Aset Serupa di Wilayah Ini
                        </h3>
                        <div class="space-y-3">
                            @foreach($relatedAssets as $rel)
                                <a href="{{ route('catalog.show', $rel->slug) }}" class="flex items-center gap-3 p-2.5 rounded-2xl hover:bg-gray-50 transition group border border-transparent hover:border-gray-200">
                                    <img src="{{ $rel->thumbnail_url }}" alt="{{ $rel->nama_objek }}" class="w-14 h-14 rounded-2xl object-cover shrink-0">
                                    <div class="min-w-0 flex-grow">
                                        <h4 class="text-xs font-extrabold text-gray-900 group-hover:text-emerald-700 truncate">{{ $rel->nama_objek }}</h4>
                                        <p class="text-[11px] text-gray-500 truncate font-medium">{{ $rel->kabupaten_kota }}</p>
                                        <span class="text-[11px] font-extrabold text-emerald-700">
                                            {{ $rel->showsPriceToPublic() && $rel->estimasi_tarif_tahunan ? 'Rp ' . number_format($rel->estimasi_tarif_tahunan, 0, ',', '.') : 'Tersedia' }}
                                        </span>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

            </div>
        </div>

    </div>
</div>
@endsection

@push('scripts')
<script>
    function updateTipePemohonUI(tipe) {
        const containerBadanUsaha = document.getElementById('container-badan-usaha');
        const inputInstansi = document.getElementById('booking_nama_instansi');
        const labelNama = document.getElementById('label-nama-pemohon');
        const inputNama = document.getElementById('input_nama_pemohon');
        const identitasPerorangan = document.getElementById('container-identitas-perorangan');
        const identitasBadanUsaha = document.getElementById('container-identitas-badan-usaha');
        const setIdentitasAktif = (container, aktif) => {
            if (!container) return;
            container.classList.toggle('hidden', !aktif);
            container.querySelectorAll('input').forEach(el => { el.disabled = !aktif; el.required = aktif; });
        };
        setIdentitasAktif(identitasPerorangan, tipe !== 'badan_usaha');
        setIdentitasAktif(identitasBadanUsaha, tipe === 'badan_usaha');

        if (tipe === 'badan_usaha') {
            if (containerBadanUsaha) containerBadanUsaha.classList.remove('hidden');
            if (inputInstansi) inputInstansi.required = true;
            if (labelNama) labelNama.innerHTML = '<span>Nama Penanggung Jawab / Direktur</span> <span class="text-rose-500">*</span>';
            if (inputNama) inputNama.placeholder = 'Contoh: Ahmad Subagja (Direktur Utama)';
        } else {
            if (containerBadanUsaha) containerBadanUsaha.classList.add('hidden');
            if (inputInstansi) {
                inputInstansi.required = false;
                inputInstansi.value = '';
            }
            if (labelNama) labelNama.innerHTML = '<span>Nama Lengkap Pemohon</span> <span class="text-rose-500">*</span>';
            if (inputNama) inputNama.placeholder = 'Contoh: Dedi Koswara';
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        const inputTarifPokok = document.getElementById('simulasi-tarif-pokok');
        const rangeDurasi = document.getElementById('simulasi-durasi-range');
        const sliderDurasiDisplay = document.getElementById('slider-durasi-display');
        const btnMinus = document.getElementById('btn-stepper-minus');
        const btnPlus = document.getElementById('btn-stepper-plus');
        const hasilPokokTahunan = document.getElementById('hasil-pokok-tahunan');
        const hasilDurasiPilihan = document.getElementById('hasil-durasi-pilihan');
        const hasilTotalSewa = document.getElementById('hasil-total-sewa');
        const hasilDurasiLabel = document.getElementById('hasil-durasi-label');
        const simulasiWarningProposal = document.getElementById('simulasi-warning-proposal');
        const btnTerapkan = document.getElementById('btn-terapkan-simulasi');

        // Form elements
        const selectDurasi = document.getElementById('booking_durasi_sewa_tahun');
        const containerProposal = document.getElementById('container-proposal-bisnis');
        const inputProposal = document.getElementById('input_proposal_bisnis');

        let selectedTahun = 1;

        // Faktor penyesuaian sewa untuk pembayaran bertahap (per tahun), menurut lama sewa.
        const faktorBertahap = @json(\App\Models\Booking::INSTALLMENT_FACTORS);
        const bertahapBox = document.getElementById('hasil-bertahap-box');
        const bertahapFaktor = document.getElementById('hasil-bertahap-faktor');
        const bertahapPerTahun = document.getElementById('hasil-bertahap-pertahun');
        const bertahapTotal = document.getElementById('hasil-bertahap-total');

        function formatRupiah(number) {
            return new Intl.NumberFormat('id-ID', {
                style: 'currency',
                currency: 'IDR',
                maximumFractionDigits: 0
            }).format(number);
        }

        function setDurasi(tahun) {
            selectedTahun = Math.max(1, Math.min(10, parseInt(tahun) || 1));
            if (rangeDurasi) rangeDurasi.value = selectedTahun;
            if (sliderDurasiDisplay) {
                sliderDurasiDisplay.textContent = `${selectedTahun} Tahun`;
                if (selectedTahun > 5) {
                    sliderDurasiDisplay.className = 'text-xs font-extrabold text-amber-700 min-w-[55px] text-center';
                } else {
                    sliderDurasiDisplay.className = 'text-xs font-extrabold text-emerald-900 min-w-[55px] text-center';
                }
            }
            hitungSimulasi();
        }

        function hitungSimulasi() {
            const basePerYear = parseFloat(inputTarifPokok?.value) || 0;
            const totalSewa = basePerYear * selectedTahun;

            if (hasilPokokTahunan) {
                hasilPokokTahunan.textContent = formatRupiah(basePerYear);
            }

            if (hasilDurasiPilihan) {
                hasilDurasiPilihan.textContent = `${selectedTahun} Tahun`;
            }

            if (hasilTotalSewa) {
                hasilTotalSewa.textContent = formatRupiah(totalSewa);
            }

            if (hasilDurasiLabel) {
                hasilDurasiLabel.textContent = `Total untuk ${selectedTahun} Tahun`;
            }

            if (bertahapBox) {
                const faktor = faktorBertahap[selectedTahun];
                if (faktor && basePerYear > 0) {
                    bertahapBox.classList.remove('hidden');
                    bertahapFaktor.textContent = `${Math.round(faktor * 100)}%`;
                    bertahapPerTahun.textContent = formatRupiah(basePerYear * faktor);
                    bertahapTotal.textContent = formatRupiah(basePerYear * faktor * selectedTahun);
                } else {
                    bertahapBox.classList.add('hidden');
                }
            }

            if (simulasiWarningProposal) {
                if (selectedTahun > 5) {
                    simulasiWarningProposal.classList.remove('hidden');
                } else {
                    simulasiWarningProposal.classList.add('hidden');
                }
            }
        }

        if (rangeDurasi) {
            rangeDurasi.addEventListener('input', function () {
                setDurasi(this.value);
            });
        }

        if (btnMinus) {
            btnMinus.addEventListener('click', function () {
                setDurasi(selectedTahun - 1);
            });
        }

        if (btnPlus) {
            btnPlus.addEventListener('click', function () {
                setDurasi(selectedTahun + 1);
            });
        }

        if (inputTarifPokok && inputTarifPokok.type !== 'hidden') {
            inputTarifPokok.addEventListener('input', hitungSimulasi);
        }

        function syncProposalRequirement() {
            if (!selectDurasi || !containerProposal) return;
            const durasi = parseInt(selectDurasi.value) || 1;
            if (durasi > 5) {
                containerProposal.classList.remove('hidden');
                if (inputProposal) {
                    inputProposal.required = true;
                }
            } else {
                containerProposal.classList.add('hidden');
                if (inputProposal) {
                    inputProposal.required = false;
                }
            }
        }

        if (selectDurasi) {
            selectDurasi.addEventListener('change', syncProposalRequirement);
            syncProposalRequirement();
        }

        if (btnTerapkan) {
            btnTerapkan.addEventListener('click', function () {
                const formBooking = document.getElementById('form-booking');

                if (selectDurasi) {
                    selectDurasi.value = selectedTahun;
                    syncProposalRequirement();
                }

                if (formBooking) {
                    formBooking.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    formBooking.classList.add('ring-2', 'ring-emerald-500', 'ring-offset-2');
                    setTimeout(() => {
                        formBooking.classList.remove('ring-2', 'ring-emerald-500', 'ring-offset-2');
                    }, 1800);
                }
            });
        }

        setDurasi(1);

        // Multi-Photo Gallery & Site Plan Interactive Logic
        const mainImg = document.getElementById('main-gallery-img');
        const counterEl = document.getElementById('gallery-counter');
        const thumbBtns = document.querySelectorAll('.gallery-thumb-btn');
        const btnZoom = document.getElementById('btn-zoom-main');
        const tabBtnPhotos = document.getElementById('tab-btn-photos');
        const tabBtnSiteplan = document.getElementById('tab-btn-siteplan');
        const viewPhotos = document.getElementById('gallery-photo-view');
        const viewSiteplan = document.getElementById('gallery-siteplan-view');
        const siteplanImg = document.getElementById('siteplan-img');

        let currentActiveImgUrl = mainImg ? mainImg.src : '';

        thumbBtns.forEach(btn => {
            btn.addEventListener('click', function () {
                const url = this.getAttribute('data-img-url');
                const idx = this.getAttribute('data-index');

                if (mainImg && url) {
                    mainImg.style.opacity = '0.4';
                    setTimeout(() => {
                        mainImg.src = url;
                        mainImg.style.opacity = '1';
                        currentActiveImgUrl = url;
                    }, 150);
                }

                if (counterEl && idx) {
                    counterEl.textContent = idx;
                }

                thumbBtns.forEach(b => {
                    b.classList.remove('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                    b.classList.add('border-gray-200', 'opacity-70');
                });
                this.classList.add('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                this.classList.remove('border-gray-200', 'opacity-70');
            });
        });

        if (btnZoom) {
            btnZoom.addEventListener('click', function () {
                const targetUrl = (viewSiteplan && !viewSiteplan.classList.contains('hidden') && siteplanImg) 
                    ? siteplanImg.src 
                    : (mainImg ? mainImg.src : currentActiveImgUrl);
                if (targetUrl) {
                    window.open(targetUrl, '_blank');
                }
            });
        }

        if (tabBtnPhotos && tabBtnSiteplan && viewPhotos && viewSiteplan) {
            tabBtnPhotos.addEventListener('click', function () {
                viewPhotos.classList.remove('hidden');
                viewSiteplan.classList.add('hidden');
                tabBtnPhotos.classList.add('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                tabBtnPhotos.classList.remove('text-gray-600');
                tabBtnSiteplan.classList.remove('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                tabBtnSiteplan.classList.add('text-gray-600');
            });

            tabBtnSiteplan.addEventListener('click', function () {
                viewSiteplan.classList.remove('hidden');
                viewPhotos.classList.add('hidden');
                tabBtnSiteplan.classList.add('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                tabBtnSiteplan.classList.remove('text-gray-600');
                tabBtnPhotos.classList.remove('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                tabBtnPhotos.classList.add('text-gray-600');
            });
        }

        // ==========================================
        // Multi-Unit / Shophouse Cluster Logic
        // ==========================================
        const isMultiUnit = {{ $asset->isMultiUnit() ? 'true' : 'false' }};
        
        if (isMultiUnit) {
            const masterGalleryUrls = @json($asset->gallery_urls);
            const masterMainImgUrl = @json($asset->thumbnail_url);
            const assetUnitsData = @json($asset->units->keyBy('id'));
            const showUnitPrice = @json((bool) $asset->showsPriceToPublic());
            
            const unitCards = document.querySelectorAll('.unit-card');
            const unitSearchInput = document.getElementById('unit-search-input');
            const unitOnlyAvailCheck = document.getElementById('unit-only-available-check');
            const unitFilterBtns = document.querySelectorAll('.unit-filter-btn');
            const unitCardsContainer = document.getElementById('unit-cards-container');
            const unitSiteplanContainer = document.getElementById('unit-siteplan-container');
            const btnViewCards = document.getElementById('btn-view-cards');
            const btnViewSiteplan = document.getElementById('btn-view-siteplan');
            const quickBlokBtns = document.querySelectorAll('.btn-quick-blok');
            const unitNoResult = document.getElementById('unit-no-result');

            // Unit Photo Preview elements
            const unitPhotoIndicator = document.getElementById('unit-photo-indicator');
            const unitPhotoTitle = document.getElementById('unit-photo-title');
            const btnResetComplexPhotos = document.getElementById('btn-reset-complex-photos');
            const galleryThumbnailsStrip = document.getElementById('gallery-thumbnails-strip');
            const galleryTotalCount = document.getElementById('gallery-total-count');

            // Form Selected Units elements
            const selectedUnitsEmpty = document.getElementById('selected-units-empty');
            const selectedUnitsList = document.getElementById('selected-units-list');
            const selectedUnitsInputs = document.getElementById('selected-units-inputs');
            const selectedUnitsSummary = document.getElementById('selected-units-summary');
            const selectedUnitsTotalPrice = document.getElementById('selected-units-total-price');
            const selectedUnitsCountBadge = document.getElementById('selected-units-count-badge');
            const bookingForm = document.getElementById('form-booking');

            let currentZoneFilter = 'all';
            let currentSearchTerm = '';
            let currentOnlyAvailable = false;
            let selectedUnitIds = [];

            function resolvePhotoUrl(pathOrUrl) {
                if (!pathOrUrl || typeof pathOrUrl !== 'string') return masterMainImgUrl;
                if (pathOrUrl.startsWith('http://') || pathOrUrl.startsWith('https://')) {
                    return pathOrUrl;
                }
                if (pathOrUrl.startsWith('/storage/')) {
                    return pathOrUrl;
                }
                return `/storage/${pathOrUrl.replace(/^\/+/, '')}`;
            }

            // 1. Reactive Unit Photo Preview
            function previewUnitPhotos(unitId, shouldScroll = false) {
                const unit = assetUnitsData[unitId];
                if (!unit) return;

                // Pastikan tab Foto Lapangan aktif jika user sedang di tab denah/video
                if (tabBtnPhotos && viewPhotos && viewPhotos.classList.contains('hidden')) {
                    tabBtnPhotos.click();
                }

                // Resolusi foto utama unit
                const rawPrimary = unit.thumbnail_url || unit.foto_utama || masterMainImgUrl;
                const primaryPhoto = resolvePhotoUrl(rawPrimary);

                // Resolusi galeri unit
                let rawGallery = [];
                if (Array.isArray(unit.gallery_urls) && unit.gallery_urls.length > 0) {
                    rawGallery = unit.gallery_urls;
                } else if (Array.isArray(unit.foto_galeri) && unit.foto_galeri.length > 0) {
                    rawGallery = unit.foto_galeri;
                } else {
                    rawGallery = [primaryPhoto];
                }

                const galleryPhotos = rawGallery.map(u => resolvePhotoUrl(u));

                if (mainImg) {
                    mainImg.style.opacity = '0.3';
                    mainImg.onerror = function() {
                        this.onerror = null;
                        this.src = masterMainImgUrl;
                    };
                    mainImg.src = primaryPhoto;
                    setTimeout(() => {
                        mainImg.style.opacity = '1';
                        currentActiveImgUrl = primaryPhoto;
                    }, 100);
                }

                if (unitPhotoIndicator && unitPhotoTitle) {
                    unitPhotoTitle.textContent = `Foto Ruko ${unit.nomor_unit} (${unit.kategori_label})`;
                    unitPhotoIndicator.classList.remove('hidden');
                }

                if (galleryTotalCount) {
                    galleryTotalCount.textContent = galleryPhotos.length;
                }
                if (counterEl) {
                    counterEl.textContent = '1';
                }

                // Rebuild gallery thumbnails strip for this unit
                if (galleryThumbnailsStrip) {
                    galleryThumbnailsStrip.innerHTML = '';
                    galleryPhotos.forEach((url, idx) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = `gallery-thumb-btn shrink-0 w-16 h-12 sm:w-20 sm:h-14 rounded-xl overflow-hidden border-2 ${idx === 0 ? 'border-emerald-600 ring-2 ring-emerald-500/30' : 'border-gray-200 opacity-70 hover:opacity-100'} transition cursor-pointer relative group`;
                        btn.setAttribute('data-img-url', url);
                        btn.setAttribute('data-index', idx + 1);
                        btn.innerHTML = `
                            <img src="${url}" alt="Unit ${unit.nomor_unit} Foto ${idx + 1}" class="w-full h-full object-cover" onerror="this.onerror=null;this.src='${masterMainImgUrl}';">
                            <span class="absolute bottom-0.5 right-0.5 bg-black/60 text-white text-[8px] font-black px-1 rounded">${idx + 1}</span>
                        `;
                        btn.addEventListener('click', function () {
                            if (mainImg) {
                                mainImg.style.opacity = '0.4';
                                mainImg.src = url;
                                setTimeout(() => {
                                    mainImg.style.opacity = '1';
                                    currentActiveImgUrl = url;
                                }, 100);
                            }
                            if (counterEl) counterEl.textContent = idx + 1;
                            galleryThumbnailsStrip.querySelectorAll('.gallery-thumb-btn').forEach(b => {
                                b.classList.remove('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                                b.classList.add('border-gray-200', 'opacity-70');
                            });
                            this.classList.add('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                            this.classList.remove('border-gray-200', 'opacity-70');
                        });
                        galleryThumbnailsStrip.appendChild(btn);
                    });

                    // Add "Kembali ke Kawasan" button thumbnail
                    const btnBackThumb = document.createElement('button');
                    btnBackThumb.type = 'button';
                    btnBackThumb.className = 'shrink-0 px-3 h-12 sm:h-14 rounded-xl bg-gray-100 hover:bg-gray-200 border border-gray-300 text-gray-700 text-[10px] font-extrabold flex flex-col items-center justify-center transition cursor-pointer';
                    btnBackThumb.innerHTML = `
                        <svg class="w-3.5 h-3.5 text-gray-500 mb-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                        <span>Foto Kawasan</span>
                    `;
                    btnBackThumb.addEventListener('click', resetComplexPhotos);
                    galleryThumbnailsStrip.appendChild(btnBackThumb);
                }

                // If shouldScroll is true, scroll up smoothly to the gallery preview stage
                if (shouldScroll) {
                    const targetEl = document.getElementById('gallery-photo-view') || mainImg;
                    if (targetEl) {
                        targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }
            }

            // Restore Complex Master Photos
            function resetComplexPhotos() {
                if (mainImg) {
                    mainImg.style.opacity = '0.3';
                    setTimeout(() => {
                        mainImg.src = masterMainImgUrl;
                        mainImg.style.opacity = '1';
                        currentActiveImgUrl = masterMainImgUrl;
                    }, 120);
                }

                if (unitPhotoIndicator) {
                    unitPhotoIndicator.classList.add('hidden');
                }

                if (galleryTotalCount) {
                    galleryTotalCount.textContent = masterGalleryUrls.length;
                }
                if (counterEl) {
                    counterEl.textContent = '1';
                }

                // Restore original thumbnails
                if (galleryThumbnailsStrip) {
                    galleryThumbnailsStrip.innerHTML = '';
                    masterGalleryUrls.forEach((url, idx) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = `gallery-thumb-btn shrink-0 w-16 h-12 sm:w-20 sm:h-14 rounded-xl overflow-hidden border-2 ${idx === 0 ? 'border-emerald-600 ring-2 ring-emerald-500/30' : 'border-gray-200 opacity-70 hover:opacity-100'} transition cursor-pointer relative group`;
                        btn.setAttribute('data-img-url', url);
                        btn.setAttribute('data-index', idx + 1);
                        btn.innerHTML = `
                            <img src="${url}" alt="Sudut ${idx + 1}" class="w-full h-full object-cover">
                            <span class="absolute bottom-0.5 right-0.5 bg-black/60 text-white text-[8px] font-black px-1 rounded">${idx + 1}</span>
                        `;
                        btn.addEventListener('click', function () {
                            if (mainImg) {
                                mainImg.style.opacity = '0.4';
                                setTimeout(() => {
                                    mainImg.src = url;
                                    mainImg.style.opacity = '1';
                                    currentActiveImgUrl = url;
                                }, 120);
                            }
                            if (counterEl) counterEl.textContent = idx + 1;
                            galleryThumbnailsStrip.querySelectorAll('.gallery-thumb-btn').forEach(b => {
                                b.classList.remove('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                                b.classList.add('border-gray-200', 'opacity-70');
                            });
                            this.classList.add('border-emerald-600', 'ring-2', 'ring-emerald-500/30');
                            this.classList.remove('border-gray-200', 'opacity-70');
                        });
                        galleryThumbnailsStrip.appendChild(btn);
                    });
                }
            }

            if (btnResetComplexPhotos) {
                btnResetComplexPhotos.addEventListener('click', resetComplexPhotos);
            }

            // 2. Unit Selection & Multi-Unit Booking Cart
            function toggleSelectUnit(unitId) {
                const idInt = parseInt(unitId);
                const unit = assetUnitsData[idInt];
                if (!unit || unit.status_ketersediaan === 'tersewa') return;

                const index = selectedUnitIds.indexOf(idInt);
                if (index > -1) {
                    selectedUnitIds.splice(index, 1);
                } else {
                    selectedUnitIds.push(idInt);
                }

                previewUnitPhotos(idInt);
                syncSelectedUnitsUI();
            }

            function syncSelectedUnitsUI() {
                // Update unit cards styling
                unitCards.forEach(card => {
                    const cardId = parseInt(card.getAttribute('data-unit-id'));
                    const isSelected = selectedUnitIds.includes(cardId);
                    const btnSelect = card.querySelector('.btn-toggle-select-unit');
                    const labelSelect = card.querySelector('.btn-label-select');

                    if (isSelected) {
                        card.classList.add('border-emerald-500', 'bg-emerald-50/40', 'ring-2', 'ring-emerald-500/20');
                        card.classList.remove('border-gray-200');
                        if (btnSelect) {
                            btnSelect.classList.remove('bg-emerald-600', 'hover:bg-emerald-700');
                            btnSelect.classList.add('bg-rose-600', 'hover:bg-rose-700');
                        }
                        if (labelSelect) labelSelect.textContent = '✓ Terpilih (Batal)';
                    } else {
                        card.classList.remove('border-emerald-500', 'bg-emerald-50/40', 'ring-2', 'ring-emerald-500/20');
                        card.classList.add('border-gray-200');
                        if (btnSelect) {
                            btnSelect.classList.add('bg-emerald-600', 'hover:bg-emerald-700');
                            btnSelect.classList.remove('bg-rose-600', 'hover:bg-rose-700');
                        }
                        if (labelSelect) labelSelect.textContent = 'Pilih Ruko';
                    }
                });

                // Update form booking container
                if (!selectedUnitsEmpty || !selectedUnitsList || !selectedUnitsInputs) return;

                if (selectedUnitIds.length === 0) {
                    selectedUnitsEmpty.classList.remove('hidden');
                    selectedUnitsList.classList.add('hidden');
                    selectedUnitsSummary?.classList.add('hidden');
                    selectedUnitsCountBadge?.classList.add('hidden');
                    selectedUnitsInputs.innerHTML = '';
                    selectedUnitsList.innerHTML = '';
                    
                    // Reset simulation base price to 0 or asset baseline
                    if (inputTarifPokok) {
                        inputTarifPokok.value = 0;
                        hitungSimulasi();
                    }
                } else {
                    selectedUnitsEmpty.classList.add('hidden');
                    selectedUnitsList.classList.remove('hidden');
                    selectedUnitsSummary?.classList.remove('hidden');
                    if (selectedUnitsCountBadge) {
                        selectedUnitsCountBadge.textContent = `${selectedUnitIds.length} Unit`;
                        selectedUnitsCountBadge.classList.remove('hidden');
                    }

                    let totalPrice = 0;
                    selectedUnitsList.innerHTML = '';
                    selectedUnitsInputs.innerHTML = '';

                    selectedUnitIds.forEach((id, idx) => {
                        const unit = assetUnitsData[id];
                        if (!unit) return;

                        const price = parseFloat(unit.tarif_tahunan) || 0;
                        totalPrice += price;

                        // Create hidden input
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'selected_units[]';
                        input.value = id;
                        selectedUnitsInputs.appendChild(input);

                        if (idx === 0) {
                            const mainInput = document.createElement('input');
                            mainInput.type = 'hidden';
                            mainInput.name = 'asset_unit_id';
                            mainInput.value = id;
                            selectedUnitsInputs.appendChild(mainInput);
                        }

                        // Create chip in list
                        const item = document.createElement('div');
                        item.className = 'flex items-center justify-between p-2 rounded-xl bg-white border border-emerald-200 shadow-2xs text-xs';
                        item.innerHTML = `
                            <div class="flex items-center gap-2 truncate">
                                <span class="w-2 h-2 rounded-full bg-emerald-500 shrink-0"></span>
                                <div class="truncate">
                                    <strong class="text-gray-900 font-black">Blok ${unit.nomor_unit}</strong>
                                    <span class="text-gray-500 text-[11px] ml-1">(${unit.kategori_label})</span>
                                </div>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                ${showUnitPrice ? `<span class="font-extrabold text-emerald-800">${formatRupiah(price)}</span>` : ''}
                                <button type="button" class="btn-remove-unit text-gray-400 hover:text-rose-600 transition p-1 cursor-pointer" data-unit-id="${id}" title="Hapus unit ini">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </div>
                        `;

                        item.querySelector('.btn-remove-unit')?.addEventListener('click', (e) => {
                            e.stopPropagation();
                            toggleSelectUnit(id);
                        });

                        selectedUnitsList.appendChild(item);
                    });

                    if (selectedUnitsTotalPrice) {
                        selectedUnitsTotalPrice.textContent = formatRupiah(totalPrice) + '/thn';
                    }

                    // Feed total price into the simulation calculator
                    if (inputTarifPokok) {
                        inputTarifPokok.value = totalPrice;
                        hitungSimulasi();
                    }
                }
            }

            // Bind click events on cards and buttons
            unitCards.forEach(card => {
                const unitId = parseInt(card.getAttribute('data-unit-id'));

                // Card body click: preview photos & smooth scroll to gallery
                card.addEventListener('click', function (e) {
                    if (e.target.closest('button') || e.target.closest('a')) return;
                    previewUnitPhotos(unitId, true);
                });

                // Toggle select button click
                const btnToggle = card.querySelector('.btn-toggle-select-unit');
                if (btnToggle) {
                    btnToggle.addEventListener('click', function (e) {
                        e.stopPropagation();
                        toggleSelectUnit(unitId);
                    });
                }

                // Preview photo button click
                const btnPreview = card.querySelector('.btn-preview-unit-photo');
                if (btnPreview) {
                    btnPreview.addEventListener('click', function (e) {
                        e.stopPropagation();
                        previewUnitPhotos(unitId, true);
                    });
                }
            });

            // 3. Search & Filter Handlers
            function applyFilters() {
                let matchCount = 0;

                unitCards.forEach(card => {
                    const nomor = card.getAttribute('data-unit-nomor')?.toLowerCase() || '';
                    const blok = card.getAttribute('data-unit-blok')?.toLowerCase() || '';
                    const zona = card.getAttribute('data-unit-zona') || '';
                    const label = card.getAttribute('data-unit-label')?.toLowerCase() || '';
                    const isAvailable = card.getAttribute('data-unit-available') === '1';

                    const matchesSearch = !currentSearchTerm || 
                        nomor.includes(currentSearchTerm) || 
                        blok.includes(currentSearchTerm) || 
                        label.includes(currentSearchTerm);

                    const matchesZone = currentZoneFilter === 'all' || zona === currentZoneFilter;
                    const matchesAvail = !currentOnlyAvailable || isAvailable;

                    if (matchesSearch && matchesZone && matchesAvail) {
                        card.classList.remove('hidden');
                        matchCount++;
                    } else {
                        card.classList.add('hidden');
                    }
                });

                if (unitNoResult) {
                    if (matchCount === 0) {
                        unitNoResult.classList.remove('hidden');
                    } else {
                        unitNoResult.classList.add('hidden');
                    }
                }
            }

            if (unitSearchInput) {
                unitSearchInput.addEventListener('input', function () {
                    currentSearchTerm = this.value.trim().toLowerCase();
                    applyFilters();
                });
            }

            if (unitOnlyAvailCheck) {
                unitOnlyAvailCheck.addEventListener('change', function () {
                    currentOnlyAvailable = this.checked;
                    applyFilters();
                });
            }

            unitFilterBtns.forEach(btn => {
                btn.addEventListener('click', function () {
                    unitFilterBtns.forEach(b => {
                        b.classList.remove('bg-emerald-700', 'text-white', 'shadow-2xs');
                        b.classList.add('bg-white', 'text-gray-700', 'border', 'border-gray-200');
                    });
                    this.classList.remove('bg-white', 'text-gray-700', 'border', 'border-gray-200');
                    this.classList.add('bg-emerald-700', 'text-white', 'shadow-2xs');

                    currentZoneFilter = this.getAttribute('data-zone') || 'all';
                    applyFilters();
                });
            });

            // 4. Site Plan vs Cards Switcher
            if (btnViewCards && btnViewSiteplan && unitCardsContainer && unitSiteplanContainer) {
                btnViewCards.addEventListener('click', function () {
                    unitCardsContainer.classList.remove('hidden');
                    unitSiteplanContainer.classList.add('hidden');
                    btnViewCards.classList.add('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                    btnViewCards.classList.remove('text-gray-600');
                    btnViewSiteplan.classList.remove('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                    btnViewSiteplan.classList.add('text-gray-600');
                });

                btnViewSiteplan.addEventListener('click', function () {
                    unitSiteplanContainer.classList.remove('hidden');
                    unitCardsContainer.classList.add('hidden');
                    btnViewSiteplan.classList.add('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                    btnViewSiteplan.classList.remove('text-gray-600');
                    btnViewCards.classList.remove('bg-white', 'text-emerald-800', 'font-extrabold', 'shadow-2xs');
                    btnViewCards.classList.add('text-gray-600');
                });
            }

            // Quick cluster jump buttons
            quickBlokBtns.forEach(btn => {
                btn.addEventListener('click', function () {
                    const blokKey = this.getAttribute('data-blok');
                    if (!blokKey) return;

                    // Switch to cards view
                    if (btnViewCards) btnViewCards.click();

                    // Put blok into search input and apply filter
                    if (unitSearchInput) {
                        unitSearchInput.value = blokKey;
                        currentSearchTerm = blokKey.toLowerCase();
                        applyFilters();
                        unitCardsContainer?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            });

            // Form Submit Guard: prevent submitting without selecting any unit
            if (bookingForm) {
                bookingForm.addEventListener('submit', function (e) {
                    if (selectedUnitIds.length === 0) {
                        e.preventDefault();
                        const unitSection = document.getElementById('section-multi-unit');
                        if (unitSection) {
                            unitSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                            unitSection.classList.add('ring-4', 'ring-rose-500/50');
                            setTimeout(() => {
                                unitSection.classList.remove('ring-4', 'ring-rose-500/50');
                            }, 2500);
                        }
                        alert('Silakan pilih minimal 1 unit ruko pada denah / daftar unit sebelum mengajukan minat sewa.');
                    }
                });
            }
        }
    });
</script>

@if($asset->latitude && $asset->longitude)
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const lat = {{ (float) $asset->latitude }};
        const lng = {{ (float) $asset->longitude }};

        const map = L.map('single-asset-map').setView([lat, lng], 15);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap kontributor &bull; BPKAD Jabar'
        }).addTo(map);

        const customMarkerIcon = L.divIcon({
            className: 'custom-single-marker',
            html: '<div style="background-color: #059669; width: 18px; height: 18px; border-radius: 50%; border: 3px solid #ffffff; box-shadow: 0 4px 10px rgba(0,0,0,0.25);"></div>',
            iconSize: [18, 18],
            iconAnchor: [9, 9]
        });

        const marker = L.marker([lat, lng], { icon: customMarkerIcon }).addTo(map);
        marker.bindPopup(`
            <div class="p-3 text-gray-800">
                <span class="inline-block px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-600 text-white mb-1.5">
                    {{ $asset->status_ketersediaan === 'tersedia' ? 'Siap Disewa' : 'Aset BMD' }}
                </span>
                <strong class="block text-xs font-extrabold text-gray-900 leading-snug">{{ $asset->nama_objek }}</strong>
                <p class="text-[11px] text-gray-500 mt-1 font-medium">{{ $asset->kabupaten_kota }}</p>
            </div>
        `).openPopup();
    });
</script>
@endif
@endpush
