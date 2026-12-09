@extends('layouts.app')
@section('title', 'Riwayat Kunjungan')
@section('content')
@php
    $statusLabel = ['WAITING' => 'Menunggu', 'CALLED' => 'Dipanggil', 'SERVING' => 'Dilayani', 'COMPLETED' => 'Selesai', 'CANCELLED' => 'Dibatalkan'];
    $today = today();
@endphp
<div class="page-title">
    <div>
        <p class="eyebrow">Masyarakat</p>
        <h1>Riwayat kunjungan</h1>
        <p>Semua antrean yang pernah Anda ambil, dari yang terbaru. Hanya terlihat oleh Anda.</p>
    </div>
</div>

<section class="history-summary" aria-label="Ringkasan riwayat">
    <article class="panel"><span>Total kunjungan</span><strong>{{ number_format((int) $summary->total, 0, ',', '.') }}</strong></article>
    <article class="panel"><span>Selesai dilayani</span><strong>{{ number_format((int) $summary->selesai, 0, ',', '.') }}</strong></article>
    <article class="panel"><span>Dibatalkan</span><strong>{{ number_format((int) $summary->batal, 0, ',', '.') }}</strong></article>
    <article class="panel"><span>Terakhir dilayani</span><strong>{{ $summary->terakhir ? \Carbon\Carbon::parse($summary->terakhir)->translatedFormat('d M Y') : '–' }}</strong></article>
</section>

<nav class="tabs" aria-label="Saring status">
    <a href="{{ route('my-queues.history') }}" @class(['active' => ! $status])>Semua</a>
    @foreach ($statuses as $value => $label)
        <a href="{{ route('my-queues.history', ['status' => $value]) }}" @class(['active' => $status === $value])>{{ $label }}</a>
    @endforeach
</nav>

@if ($queues->isEmpty())
    <div class="empty">
        @if ($status)
            Tidak ada kunjungan dengan status ini.
        @else
            Anda belum pernah mengambil antrean. <a href="{{ route('home') }}#cari-puskesmas">Cari puskesmas</a> untuk mengambil antrean pertama.
        @endif
    </div>
@else
    <div class="panel history-table-wrap">
        <table class="history-table">
            <thead>
                <tr><th scope="col">Tanggal</th><th scope="col">Puskesmas</th><th scope="col">Layanan</th><th scope="col">Jam layanan</th><th scope="col">No.</th><th scope="col">Status</th><th scope="col">Keterangan</th></tr>
            </thead>
            <tbody>
                @foreach ($queues as $queue)
                    @php
                        $schedule = $queue->schedule;
                        $date = $queue->tanggal_daftar;
                        $timing = $date->isSameDay($today) ? 'Hari ini' : ($date->lt($today) ? 'Sudah lewat' : 'Akan datang');
                    @endphp
                    <tr>
                        <td><strong>{{ $date->translatedFormat('d M Y') }}</strong><small>{{ $date->translatedFormat('l') }}</small></td>
                        <td>{{ $schedule?->puskesmas?->nama_puskesmas ?? '–' }}</td>
                        <td>{{ $schedule?->service?->nama_layanan ?? '–' }}@if ($schedule?->nama_dokter)<small>{{ $schedule->nama_dokter }}</small>@endif</td>
                        <td>{{ $schedule ? substr($schedule->jam_buka, 0, 5).'–'.substr($schedule->jam_tutup, 0, 5) : '–' }}</td>
                        <td>{{ str_pad($queue->nomor_antrean, 3, '0', STR_PAD_LEFT) }}</td>
                        <td><span class="status {{ strtolower($queue->status_antrean) }}">{{ $statusLabel[$queue->status_antrean] ?? $queue->status_antrean }}</span></td>
                        <td>{{ $timing }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="history-pagination">{{ $queues->links('pagination::simple-default') }}</div>
@endif
@endsection
