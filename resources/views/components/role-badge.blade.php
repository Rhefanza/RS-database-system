@if (auth()->check() && in_array(auth()->user()->role, ['PETUGAS', 'ADMIN'], true))
    <aside class="role-badge" aria-label="Role akun saat ini">
        <strong>{{ auth()->user()->role === 'PETUGAS' ? 'Petugas/'.(auth()->user()->puskesmas?->nama_puskesmas ?? 'Puskesmas') : 'Admin/Dinas Kesehatan' }}</strong>
    </aside>
@endif
