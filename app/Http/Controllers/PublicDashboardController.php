<?php

namespace App\Http\Controllers;

use App\Support\PublicDashboard;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Dashboard untuk masyarakat dan pengunjung umum (tanpa login).
 *
 * Semua bagian (keramaian per hari, jadwal layanan, puskesmas dengan keramaian terendah) terbuka untuk siapa pun.
 * Riwayat pribadi pasien ada di halaman terpisah (route my-queues.history).
 */
class PublicDashboardController extends Controller
{
    public function index(Request $request): View
    {
        try {
            $meta = (new PublicDashboard)->meta();
            $error = null;
        } catch (Throwable $exception) {
            report($exception);
            $meta = null;
            $error = $exception->getMessage();
        }

        return view('analytics.public', [
            'meta' => $meta,
            'dwError' => $error,
            'isOfficer' => false,
            'isPublic' => true,
            'dataUrl' => route('public.dashboard.data'),
            'initialFilters' => $request->only(['puskesmas', 'layanan']),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'puskesmas' => ['nullable', 'integer', 'min:1'],
            'layanan' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            return response()->json((new PublicDashboard($filters))->payload());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Data dashboard belum tersedia. Silakan coba lagi nanti.'], 503);
        }
    }
}
