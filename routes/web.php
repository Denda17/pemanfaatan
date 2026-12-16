<?php

use App\Http\Controllers\AssetCatalogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingDocumentAccessController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LeaseController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\RegulasiController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

// Autentikasi Pemohon / Calon Mitra
Route::get('/daftar', [AuthController::class, 'showRegister'])->name('register');
Route::post('/daftar', [AuthController::class, 'register'])
    ->middleware('throttle:register')
    ->name('register.submit');
Route::get('/masuk', [AuthController::class, 'showLogin'])->name('login');
Route::post('/masuk', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('login.submit');
Route::post('/keluar', [AuthController::class, 'logout'])->name('logout');

Route::middleware('guest')->group(function () {
    Route::get('/lupa-kata-sandi', [PasswordResetController::class, 'showForgot'])->name('password.request');
    Route::post('/lupa-kata-sandi', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:password-reset')
        ->name('password.email');
    Route::get('/atur-ulang-kata-sandi/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/atur-ulang-kata-sandi', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:password-reset')
        ->name('password.update');
});

Route::get('/katalog', [AssetCatalogController::class, 'index'])->name('catalog.index');
Route::get('/aset-siap-sewa', [AssetCatalogController::class, 'siapSewa'])->name('catalog.siap-sewa');
Route::get('/aset/{slug}', [AssetCatalogController::class, 'show'])->name('catalog.show');

Route::get('/dasar-hukum', [RegulasiController::class, 'index'])->name('regulasi.index');
Route::get('/dasar-hukum/preview/{slug}', [RegulasiController::class, 'preview'])->name('regulasi.preview');
Route::get('/dasar-hukum/unduh/{slug}', [RegulasiController::class, 'download'])->name('regulasi.download');

Route::post('/aset/{slug}/booking', [BookingController::class, 'store'])
    ->middleware(['auth', 'throttle:booking-submit'])
    ->name('booking.store');

Route::get('/pengajuan-saya', [BookingController::class, 'myBookings'])
    ->middleware('auth')
    ->name('booking.my');

Route::get('/sewa-saya', [LeaseController::class, 'index'])
    ->middleware('auth')
    ->name('lease.my');

Route::get('/status-booking', [BookingController::class, 'tracker'])->name('booking.tracker');
Route::get('/status-booking/{kode}', [BookingController::class, 'showStatus'])
    ->middleware('auth')
    ->name('booking.status');

Route::get('/status-booking/{kode}/surat-permohonan', [BookingController::class, 'downloadSuratPermohonan'])
    ->middleware('auth')
    ->name('booking.surat-permohonan');

Route::get('/status-booking/{kode}/surat-pernyataan', [BookingController::class, 'downloadSuratPernyataan'])
    ->middleware('auth')
    ->name('booking.surat-pernyataan');

Route::get('/status-booking/{kode}/surat-badan-hukum', [BookingController::class, 'downloadSuratBadanHukum'])
    ->middleware('auth')
    ->name('booking.surat-badan-hukum');

Route::post('/status-booking/{kode}/upload-dokumen', [BookingController::class, 'uploadDocument'])
    ->middleware(['auth', 'throttle:uploads'])
    ->name('booking.upload-dokumen');

Route::post('/status-booking/{kode}/upload-all', [BookingController::class, 'uploadAllDocuments'])
    ->middleware(['auth', 'throttle:uploads'])
    ->name('booking.upload-all');

Route::post('/status-booking/{kode}/minta-kode-termin', [BookingController::class, 'requestTerminPaymentCode'])
    ->middleware(['auth', 'throttle:uploads'])
    ->name('booking.request-termin-code');

Route::post('/status-booking/{kode}/upload-termin', [BookingController::class, 'uploadTerminPayment'])
    ->middleware(['auth', 'throttle:uploads'])
    ->name('booking.upload-termin');

// Akses Aman Dokumen Permohonan & Pembayaran (UU PDP)
Route::middleware(['auth', 'throttle:document-access'])->group(function () {
    Route::get('/booking-documents/{document}/view', [BookingDocumentAccessController::class, 'viewDocument'])
        ->name('booking.documents.view')
        ->whereNumber('document');
    Route::get('/booking-documents/{document}/download', [BookingDocumentAccessController::class, 'downloadDocument'])
        ->name('booking.documents.download')
        ->whereNumber('document');
    Route::get('/booking-payments/{payment}/view', [BookingDocumentAccessController::class, 'viewPaymentProof'])
        ->name('booking.payments.view')
        ->whereNumber('payment');
    Route::get('/booking-payments/{payment}/skpd', [BookingDocumentAccessController::class, 'viewSkpd'])
        ->name('booking.payments.skpd')
        ->whereNumber('payment');
    Route::get('/booking-payments/{payment}/kode-bayar', [BookingDocumentAccessController::class, 'viewBillingCode'])
        ->name('booking.payments.billing-code')
        ->whereNumber('payment');
    Route::get('/status-booking/{booking}/proposal-bisnis', [BookingDocumentAccessController::class, 'viewProposal'])
        ->name('booking.proposal.view')
        ->whereNumber('booking');
    Route::get('/status-booking/{booking}/berita-acara-seleksi', [BookingDocumentAccessController::class, 'viewBeritaAcaraSeleksi'])
        ->name('booking.beauty-contest.berita-acara')
        ->whereNumber('booking');
});

// Pengalihan Login Admin ke Portal Login Terpadu
Route::get('/admin/login', function () {
    return redirect()->route('login');
})->name('filament.admin.auth.login');

Route::post('/admin/login', [AuthController::class, 'login'])->middleware('throttle:login');
