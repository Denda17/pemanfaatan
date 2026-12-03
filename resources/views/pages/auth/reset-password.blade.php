@extends('layouts.app')

@section('title', 'Atur Ulang Kata Sandi - SIP-BMD Jabar')

@section('content')
<div class="relative bg-mesh-light min-h-[calc(100vh-160px)] py-12 lg:py-16 overflow-hidden flex items-center justify-center">
    <div class="max-w-md w-full mx-auto px-4 sm:px-6 relative z-10">
        <div class="text-center mb-8">
            <div class="inline-flex items-center gap-2 px-3.5 py-1 rounded-full bg-emerald-50 text-emerald-800 text-xs font-extrabold mb-3 border border-emerald-200/80 shadow-2xs">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                Pemulihan Akun
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-gray-900">Atur Ulang Kata Sandi</h1>
        </div>

        @if (session('success'))
            <div class="mb-6 p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-xs font-medium leading-relaxed">{{ session('success') }}</div>
        @endif

        <div class="bg-white rounded-3xl p-6 sm:p-8 border border-gray-200/90 shadow-xl shadow-gray-200/50">
            @if ($errors->any())
                <div class="mb-6 p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs">
                    <ul class="list-disc list-inside space-y-0.5 font-medium text-rose-700">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <form action="{{ route('password.update') }}" method="POST" class="space-y-5">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div>
                    <label for="email" class="block text-xs font-extrabold uppercase tracking-wider text-gray-700 mb-1.5">Alamat Email</label>
                    <input type="email" id="email" name="email" value="{{ old('email', $email) }}" required class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                </div>
                <div>
                    <label for="password" class="block text-xs font-extrabold uppercase tracking-wider text-gray-700 mb-1.5">Kata Sandi Baru</label>
                    <input type="password" id="password" name="password" required minlength="8" autofocus placeholder="Minimal 8 karakter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                </div>
                <div>
                    <label for="password_confirmation" class="block text-xs font-extrabold uppercase tracking-wider text-gray-700 mb-1.5">Ulangi Kata Sandi Baru</label>
                    <input type="password" id="password_confirmation" name="password_confirmation" required minlength="8" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-2xl text-xs sm:text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition">
                </div>
                <button type="submit" class="w-full py-3.5 px-6 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs sm:text-sm shadow-md shadow-emerald-600/25 transition">Simpan Kata Sandi Baru</button>
            </form>
        </div>
    </div>
</div>
@endsection
