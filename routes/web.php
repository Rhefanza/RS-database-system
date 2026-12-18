<?php

use App\Http\Controllers\ActivationController;
use App\Http\Controllers\Admin\MasterDataController;
use App\Http\Controllers\AnalyticsDashboardController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CitizenQueueController;
use App\Http\Controllers\Officer\CitizenController;
use App\Http\Controllers\Officer\QueueController;
use App\Http\Controllers\Officer\ScheduleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicDashboardController;
use App\Http\Controllers\PublicPuskesmasController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicPuskesmasController::class, 'index'])->name('home');
Route::get('/peta-puskesmas', fn () => redirect(route('home').'#peta-surabaya'))->name('puskesmas.map');
Route::get('/rekomendasi', [PublicPuskesmasController::class, 'recommendations'])->name('recommendations.index');
Route::get('/api/antrean-live', [PublicPuskesmasController::class, 'liveQueues'])->middleware('throttle:60,1')->name('api.live-queues');
Route::get('/puskesmas/{puskesmas}', [PublicPuskesmasController::class, 'show'])->name('puskesmas.show');
// Dashboard publik: bisa dibuka tanpa login. Riwayat pribadi ada di halaman "Riwayat kunjungan".
Route::get('/dashboard', [PublicDashboardController::class, 'index'])->name('public.dashboard');
Route::get('/dashboard/data', [PublicDashboardController::class, 'data'])->middleware('throttle:60,1')->name('public.dashboard.data');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->name('login.store');
    Route::get('/aktivasi', [ActivationController::class, 'create'])->name('activation.create');
    Route::post('/aktivasi', [ActivationController::class, 'store'])->name('activation.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/profil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profil', [ProfileController::class, 'update'])->name('profile.update');

    Route::middleware('role:MASYARAKAT')->group(function () {
        Route::get('/antrean-saya', [CitizenQueueController::class, 'index'])->name('my-queues.index');
        Route::get('/riwayat-kunjungan', [CitizenQueueController::class, 'history'])->name('my-queues.history');
        Route::post('/antrean/{schedule}', [CitizenQueueController::class, 'store'])->name('my-queues.store');
        Route::delete('/antrean/{queue}', [CitizenQueueController::class, 'destroy'])->name('my-queues.destroy');
    });

    Route::prefix('pengelola')->middleware('role:PETUGAS')->group(function () {
        Route::get('/analitik', [AnalyticsDashboardController::class, 'index'])->name('officer.analytics.index');
        Route::get('/analitik/data', [AnalyticsDashboardController::class, 'data'])->name('officer.analytics.data');
        Route::get('/analitik/layanan/{layanan}', [AnalyticsDashboardController::class, 'service'])->whereNumber('layanan')->name('officer.analytics.service');
        Route::get('/jadwal', [ScheduleController::class, 'index'])->name('officer.schedules.index');
        Route::post('/jadwal', [ScheduleController::class, 'store'])->name('officer.schedules.store');
        Route::put('/jadwal/{schedule}', [ScheduleController::class, 'update'])->name('officer.schedules.update');
        Route::delete('/jadwal/{schedule}', [ScheduleController::class, 'destroy'])->name('officer.schedules.destroy');
        Route::get('/antrean', [QueueController::class, 'index'])->name('officer.queues.index');
        Route::post('/antrean', [QueueController::class, 'store'])->name('officer.queues.store');
        Route::patch('/antrean/{queue}', [QueueController::class, 'update'])->name('officer.queues.update');
        Route::delete('/antrean/{queue}', [QueueController::class, 'destroy'])->name('officer.queues.destroy');
        Route::get('/masyarakat', [CitizenController::class, 'index'])->name('officer.citizens.index');
        Route::post('/masyarakat', [CitizenController::class, 'store'])->name('officer.citizens.store');
        Route::put('/masyarakat/{citizen}', [CitizenController::class, 'update'])->name('officer.citizens.update');
        Route::delete('/masyarakat/{citizen}', [CitizenController::class, 'destroy'])->name('officer.citizens.destroy');
    });

    Route::prefix('admin')->middleware('role:ADMIN')->group(function () {
        Route::get('/', [MasterDataController::class, 'index'])->name('admin.master.index');
        Route::get('/analitik', [AnalyticsDashboardController::class, 'index'])->name('admin.analytics.index');
        Route::get('/analitik/data', [AnalyticsDashboardController::class, 'data'])->name('admin.analytics.data');
        Route::get('/analitik/layanan/{layanan}', [AnalyticsDashboardController::class, 'service'])->whereNumber('layanan')->name('admin.analytics.service');
        Route::get('/analitik/puskesmas/{puskesmas}', [AnalyticsDashboardController::class, 'puskesmas'])->whereNumber('puskesmas')->name('admin.analytics.puskesmas');
        Route::post('/kecamatan', [MasterDataController::class, 'storeDistrict'])->name('admin.districts.store');
        Route::put('/kecamatan/{district}', [MasterDataController::class, 'updateDistrict'])->name('admin.districts.update');
        Route::delete('/kecamatan/{district}', [MasterDataController::class, 'destroyDistrict'])->name('admin.districts.destroy');
        Route::post('/petugas', [MasterDataController::class, 'storeOfficer'])->name('admin.officers.store');
        Route::put('/akun/{account}', [MasterDataController::class, 'updateAccount'])->name('admin.accounts.update');
        Route::delete('/akun/{account}', [MasterDataController::class, 'destroyAccount'])->name('admin.accounts.destroy');
        Route::post('/puskesmas', [MasterDataController::class, 'storePuskesmas'])->name('admin.puskesmas.store');
        Route::put('/puskesmas/{puskesmas}', [MasterDataController::class, 'updatePuskesmas'])->name('admin.puskesmas.update');
        Route::delete('/puskesmas/{puskesmas}', [MasterDataController::class, 'destroyPuskesmas'])->name('admin.puskesmas.destroy');
        Route::post('/layanan', [MasterDataController::class, 'storeService'])->name('admin.services.store');
        Route::put('/layanan/{service}', [MasterDataController::class, 'updateService'])->name('admin.services.update');
        Route::delete('/layanan/{service}', [MasterDataController::class, 'destroyService'])->name('admin.services.destroy');
    });
});
