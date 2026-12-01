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
 * Bagian umum (keramaian per hari, jadwal layanan, puskesmas yang lebih sepi) terbuka untuk siapa pun.
 * Bagian "Riwayat saya" hanya dikirim untuk akun MASYARAKAT yang login, dan hanya berisi data akun itu sendiri.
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
            'isCitizen' => $request->user()?->role === 'MASYARAKAT',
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
            $dashboard = new PublicDashboard($filters);
            $payload = $dashboard->payload();
            $user = $request->user();
            $payload['personal'] = $user?->role === 'MASYARAKAT' ? $dashboard->personal((int) $user->akun_id) : null;

            return response()->json($payload);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Data dashboard belum tersedia. Silakan coba lagi nanti.'], 503);
        }
    }
}
