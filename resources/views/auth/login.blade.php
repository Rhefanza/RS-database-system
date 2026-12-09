@extends('layouts.app')
@section('title', 'Masuk')
@section('content')
<section class="auth-wrap">
    <div class="auth-card" data-reveal>
        <h1>Masuk ke sistem</h1>
        <p>Gunakan akun masyarakat, petugas, atau Admin/Dinkes.</p>
        <form method="post" action="{{ route('login.store') }}" class="form-grid one">@csrf
            <label>Email<input type="email" name="email" value="{{ old('email') }}" required autofocus></label>
            <label>Kata sandi<input type="password" name="password" required></label>
            <button class="button primary" type="submit">Masuk</button>
        </form>
        {{-- Akun demo: menekan salah satu peran mengisi email dan kata sandi di form, lalu pengguna menekan "Masuk". --}}
        <details class="demo-box" data-demo-accounts>
            <summary>Coba dengan akun demo</summary>
            <p>Pilih peran untuk mengisi email dan kata sandi secara otomatis, lalu tekan <strong>Masuk</strong>.</p>
            <div class="demo-roles">
                @foreach ([
                    ['label' => 'Admin / Dinkes', 'email' => 'admin@puskesmas.test'],
                    ['label' => 'Petugas', 'email' => 'petugas_asemrowo@test'],
                    ['label' => 'Masyarakat', 'email' => 'masyarakat1@puskesmas.test'],
                ] as $demo)
                    <button class="demo-role" type="button" data-demo-email="{{ $demo['email'] }}" data-demo-password="password" aria-pressed="false">{{ $demo['label'] }}</button>
                @endforeach
            </div>
        </details>
        <script>
            (() => {
                const form = document.querySelector('form[action="{{ route('login.store') }}"]');
                const buttons = document.querySelectorAll('[data-demo-email]');
                buttons.forEach((button) => button.addEventListener('click', () => {
                    form.elements.email.value = button.dataset.demoEmail;
                    form.elements.password.value = button.dataset.demoPassword;
                    buttons.forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
                    form.querySelector('button[type="submit"]').focus();
                }));
            })();
        </script>
        <p>Belum punya akun masyarakat? <a href="{{ route('activation.create') }}">Aktivasi dengan NIK</a>.</p>
    </div>
</section>
@endsection
