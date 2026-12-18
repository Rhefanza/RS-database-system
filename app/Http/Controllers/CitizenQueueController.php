<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Queue;
use App\Models\Schedule;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CitizenQueueController extends Controller
{
    public function index(Request $request): View
    {
        $queues = Queue::with('schedule.puskesmas', 'schedule.service')
            ->where('akun_id', $request->user()->akun_id)
            ->active()
            ->latest('tanggal_daftar')
            ->latest('nomor_antrean')
            ->get();

        return view('queues.mine', compact('queues'));
    }

    /**
     * Riwayat kunjungan milik pasien yang login, dibaca langsung dari database aplikasi
     * (bukan data warehouse) sehingga antrean baru langsung terlihat tanpa menunggu ETL.
     */
    public function history(Request $request): View
    {
        $akunId = $request->user()->akun_id;
        $status = $request->query('status');
        $statuses = ['COMPLETED' => 'Selesai', 'CANCELLED' => 'Dibatalkan', 'AKTIF' => 'Masih aktif'];

        $queues = Queue::with('schedule.puskesmas', 'schedule.service')
            ->where('akun_id', $akunId)
            ->when($status === 'AKTIF', fn ($query) => $query->active())
            ->when(in_array($status, ['COMPLETED', 'CANCELLED'], true), fn ($query) => $query->where('status_antrean', $status))
            ->orderByDesc('tanggal_daftar')
            ->orderByDesc('antrean_id')
            ->paginate(15)
            ->withQueryString();

        $summary = Queue::where('akun_id', $akunId)
            ->selectRaw("COUNT(*) AS total,
                SUM(status_antrean = 'COMPLETED') AS selesai,
                SUM(status_antrean = 'CANCELLED') AS batal,
                MAX(CASE WHEN status_antrean = 'COMPLETED' THEN tanggal_daftar END) AS terakhir")
            ->first();

        return view('queues.history', [
            'queues' => $queues,
            'summary' => $summary,
            'statuses' => $statuses,
            'status' => array_key_exists((string) $status, $statuses) ? $status : null,
        ]);
    }

    public function store(Request $request, Schedule $schedule): RedirectResponse
    {
        $validated = $request->validate(['tanggal_daftar' => ['required', 'date', 'after_or_equal:today']]);
        $date = Carbon::parse($validated['tanggal_daftar']);
        $schedule->load('puskesmas', 'service');
        abort_unless(
            $request->user()->nik && $request->user()->status_data === 'AKTIF'
            && $schedule->status === 'AKTIF'
            && $schedule->service?->status === 'AKTIF'
            && $schedule->puskesmas?->status === 'AKTIF',
            403
        );
        if ($this->dayName($date) !== $schedule->hari) {
            return back()->with('error', 'Tanggal tidak sesuai dengan hari jadwal.');
        }

        $result = DB::transaction(function () use ($request, $schedule, $date) {
            User::citizens()->whereKey($request->user()->akun_id)->lockForUpdate()->firstOrFail();
            $locked = Schedule::whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();

            $existing = $locked->queues()->active()->where('akun_id', $request->user()->akun_id)->whereDate('tanggal_daftar', $date)->first();
            if ($existing) {
                return ['status' => 'existing', 'queue' => $existing];
            }

            $conflict = Queue::overlappingActiveFor($request->user()->akun_id, $locked, $date->toDateString());
            if ($conflict) {
                return ['status' => 'conflict', 'queue' => $conflict];
            }

            $activeCount = $locked->queues()->usingQuota()->whereDate('tanggal_daftar', $date)->count();
            if ($activeCount >= $locked->kapasitas) {
                return ['status' => 'full'];
            }

            return [
                'status' => 'created',
                'queue' => $locked->queues()->create([
                    'akun_id' => $request->user()->akun_id,
                    'nomor_antrean' => ((int) $locked->queues()->whereDate('tanggal_daftar', $date)->max('nomor_antrean')) + 1,
                    'tanggal_daftar' => $date,
                    'status_antrean' => 'WAITING',
                ]),
            ];
        });

        if ($result['status'] === 'existing') {
            return redirect()->route('my-queues.index')->with('error', 'Anda sudah memiliki antrean untuk jadwal dan tanggal ini.');
        }

        if ($result['status'] === 'conflict') {
            $conflict = $result['queue'];

            return back()->with('error', 'Jadwal bertabrakan dengan antrean aktif Anda di '
                .$conflict->schedule->puskesmas->nama_puskesmas.' · '
                .$conflict->schedule->service->nama_layanan.' ('
                .substr($conflict->schedule->jam_buka, 0, 5).'–'.substr($conflict->schedule->jam_tutup, 0, 5).').');
        }

        if ($result['status'] === 'full') {
            return back()->with('error', 'Kapasitas antrean sudah penuh.');
        }

        $queue = $result['queue'];

        return redirect()->route('my-queues.index')->with('success', 'Antrean nomor '.$queue->nomor_antrean.' berhasil diambil.');
    }

    public function destroy(Request $request, Queue $queue): RedirectResponse
    {
        abort_unless((int) $queue->akun_id === (int) $request->user()->akun_id, 403);
        $deleted = Queue::whereKey($queue->getKey())
            ->where('akun_id', $request->user()->akun_id)
            // Hanya WAITING: antrean berstatus akhir (COMPLETED/CANCELLED) adalah riwayat yang dimuat ke
            // data warehouse, sehingga menghapusnya akan mengubah angka pembatalan periode yang sudah lewat.
            ->where('status_antrean', 'WAITING')
            ->delete();
        if (! $deleted) {
            return back()->with('error', 'Hanya antrean yang masih menunggu yang dapat dihapus.');
        }

        return back()->with('success', 'Data antrean berhasil dihapus.');
    }

    private function dayName(Carbon $date): string
    {
        return ['Sunday' => 'MINGGU', 'Monday' => 'SENIN', 'Tuesday' => 'SELASA', 'Wednesday' => 'RABU', 'Thursday' => 'KAMIS', 'Friday' => 'JUMAT', 'Saturday' => 'SABTU'][$date->format('l')];
    }
}
