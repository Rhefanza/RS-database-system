<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\Schedule;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ScheduleController extends Controller
{
    public function index(Request $request): View
    {
        $services = Service::where('status', 'AKTIF')->orderBy('nama_layanan')->get();
        $schedules = Schedule::with('puskesmas', 'service')
            ->when($request->user()->role === 'PETUGAS', fn ($query) => $query->where('puskesmas_id', $request->user()->puskesmas_id))
            ->orderBy('hari')->orderBy('jam_buka')->get();

        return view('officer.schedules.index', compact('services', 'schedules'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->data($request);
        Schedule::create($data);

        return back()->with('success', 'Jadwal dan kapasitas ditambahkan.');
    }

    public function update(Request $request, Schedule $schedule): RedirectResponse
    {
        $this->authorizeSchedule($request, $schedule);
        $data = $this->data($request, $schedule);
        DB::transaction(function () use ($schedule, $data): void {
            $locked = Schedule::whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            $activeMaximum = (int) ($locked->queues()
                ->usingQuota()
                ->selectRaw('tanggal_daftar, COUNT(*) as total')
                ->groupBy('tanggal_daftar')
                ->pluck('total')
                ->max() ?? 0);
            abort_if((int) $data['kapasitas'] < $activeMaximum, 409, "Kapasitas tidak boleh lebih kecil dari {$activeMaximum} antrean yang sudah terdaftar pada satu tanggal.");
            if ($locked->queues()->active()->exists()) {
                foreach (['layanan_id', 'hari', 'jam_buka', 'jam_tutup'] as $field) {
                    $current = in_array($field, ['jam_buka', 'jam_tutup']) ? substr($locked->$field, 0, 5) : (string) $locked->$field;
                    abort_if($current !== (string) $data[$field], 409, 'Selesaikan antrean aktif sebelum mengubah layanan atau waktu jadwal.');
                }
            }
            $locked->update($data);
        });

        return back()->with('success', 'Jadwal dan kapasitas diperbarui.');
    }

    public function destroy(Request $request, Schedule $schedule): RedirectResponse
    {
        $this->authorizeSchedule($request, $schedule);
        if ($schedule->queues()->exists()) {
            return back()->with('error', 'Jadwal masih dipakai data antrean. Nonaktifkan saja.');
        }
        $schedule->delete();

        return back()->with('success', 'Jadwal dihapus.');
    }

    private function data(Request $request, ?Schedule $schedule = null): array
    {
        if ($request->filled('puskesmas_id')) {
            abort_unless((int) $request->input('puskesmas_id') === (int) $request->user()->puskesmas_id, 403);
        }
        $validator = Validator::make($request->all(), [
            'layanan_id' => ['required', Rule::exists('layanan', 'layanan_id')->where('status', 'AKTIF')],
            'nama_dokter' => ['nullable', 'string', 'max:1000'],
            'spesialisasi' => ['nullable', 'string', 'max:1000'],
            // Satu layanan boleh punya beberapa sesi pada hari yang sama (pagi dan sore), asalkan jamnya
            // tidak tumpang tindih; dicek di after() di bawah.
            'hari' => ['required', Rule::in(['SENIN', 'SELASA', 'RABU', 'KAMIS', 'JUMAT', 'SABTU', 'MINGGU'])],
            'jam_buka' => ['required', 'date_format:H:i'],
            'jam_tutup' => ['required', 'date_format:H:i', 'after:jam_buka'],
            'kapasitas' => ['required', 'integer', 'min:1', 'max:1000'],
            'status' => ['required', Rule::in(['AKTIF', 'NONAKTIF'])],
        ], [
            'jam_tutup.after' => 'Jam tutup harus lebih akhir daripada jam buka.',
        ]);

        // Jam sesi tidak boleh tumpang tindih dengan sesi lain dari layanan yang sama pada hari yang sama.
        // Sesi yang bersambung (pagi sampai 14.30, sore mulai 14.30) diperbolehkan.
        $validator->after(function ($validator) use ($schedule, $request): void {
            if ($validator->errors()->hasAny(['layanan_id', 'hari', 'jam_buka', 'jam_tutup'])) {
                return;
            }
            // Dibandingkan sebagai teks HH:MM di PHP: format TIME di MySQL (07:30:00) dan SQLite (07:30) berbeda.
            $open = $request->input('jam_buka');
            $close = $request->input('jam_tutup');
            $clash = Schedule::with('service')
                ->where('puskesmas_id', $request->user()->puskesmas_id)
                ->where('layanan_id', $request->input('layanan_id'))
                ->where('hari', $request->input('hari'))
                ->when($schedule, fn ($query) => $query->whereKeyNot($schedule->getKey()))
                ->get()
                ->first(fn (Schedule $other) => substr($other->jam_buka, 0, 5) < $close && substr($other->jam_tutup, 0, 5) > $open);
            if ($clash) {
                $validator->errors()->add('jam_buka', sprintf(
                    'Jam jadwal bertabrakan dengan jadwal %s hari %s %s–%s.',
                    $clash->service?->nama_layanan,
                    ucfirst(strtolower($clash->hari)),
                    substr($clash->jam_buka, 0, 5),
                    substr($clash->jam_tutup, 0, 5)
                ));
            }
        });

        $validator->after(function ($validator) use ($schedule, $request): void {
            if (! $schedule || ! $request->filled('kapasitas')) {
                return;
            }

            $largestActiveQueue = (int) ($schedule->queues()
                ->usingQuota()
                ->selectRaw('tanggal_daftar, COUNT(*) as total')
                ->groupBy('tanggal_daftar')
                ->pluck('total')
                ->max() ?? 0);

            if ((int) $request->input('kapasitas') < $largestActiveQueue) {
                $validator->errors()->add('kapasitas', "Kapasitas tidak boleh lebih kecil dari {$largestActiveQueue} antrean yang sudah terdaftar pada satu tanggal.");
            }
        });

        return $validator->validate() + ['puskesmas_id' => $request->user()->puskesmas_id];
    }

    private function authorizeSchedule(Request $request, Schedule $schedule): void
    {
        if ($request->user()->role === 'PETUGAS') {
            abort_unless((int) $schedule->puskesmas_id === (int) $request->user()->puskesmas_id, 403);
        }
    }
}
