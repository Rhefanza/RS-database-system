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
        {{-- Akun dummy untuk demo. Kata sandi disembunyikan sampai pengguna menekan tombol. --}}
        <div class="demo-box" data-demo-accounts>
            <div class="demo-box-head">
                <strong>Akun dummy</strong>
                <button class="link-button" type="button" data-demo-toggle aria-pressed="false">Tampilkan kata sandi</button>
            </div>
            @foreach (['admin@puskesmas.test', 'petugas_asemrowo@test', 'masyarakat1@puskesmas.test'] as $demoEmail)
                <code>{{ $demoEmail }} / <span data-demo-password data-value="password">••••••••</span></code>
            @endforeach
        </div>
        <script>
            (() => {
                const toggle = document.querySelector('[data-demo-toggle]');
                toggle.addEventListener('click', () => {
                    const show = toggle.getAttribute('aria-pressed') !== 'true';
                    toggle.setAttribute('aria-pressed', String(show));
                    toggle.textContent = show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi';
                    document.querySelectorAll('[data-demo-password]').forEach((el) => {
                        el.textContent = show ? el.dataset.value : '••••••••';
                    });
                });
            })();
        </script>
        <p>Belum punya akun masyarakat? <a href="{{ route('activation.create') }}">Aktivasi dengan NIK</a>.</p>
    </div>
</section>
@endsection
