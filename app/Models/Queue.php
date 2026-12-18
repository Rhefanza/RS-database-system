<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Queue extends Model
{
    public const ACTIVE_STATUSES = ['WAITING', 'CALLED', 'SERVING'];

    protected $table = 'antrean';

    protected $primaryKey = 'antrean_id';

    protected $fillable = ['akun_id', 'jadwal_id', 'nomor_antrean', 'tanggal_daftar', 'status_antrean', 'diubah_oleh'];

    protected function casts(): array
    {
        return ['nomor_antrean' => 'integer', 'tanggal_daftar' => 'date'];
    }

    /**
     * Status yang memakai kuota harian jadwal. Kapasitas adalah kuota per jadwal per tanggal,
     * jadi antrean yang sudah selesai tetap menghabiskan kuota; hanya pembatalan yang membebaskannya.
     */
    public const QUOTA_STATUSES = ['WAITING', 'CALLED', 'SERVING', 'COMPLETED'];

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status_antrean', self::ACTIVE_STATUSES);
    }

    public function scopeUsingQuota(Builder $query): Builder
    {
        return $query->whereIn('status_antrean', self::QUOTA_STATUSES);
    }

    public function scopeExpired(Builder $query): Builder
    {
        $cutoff = now()->subHours(24);

        return $query->active()->where(function (Builder $query) use ($cutoff) {
            $query->whereDate('tanggal_daftar', '<', $cutoff->toDateString())
                ->orWhere(fn (Builder $query) => $query
                    ->whereDate('tanggal_daftar', $cutoff->toDateString())
                    ->whereHas('schedule', fn (Builder $schedule) => $schedule
                        ->where('jam_tutup', '<=', $cutoff->format('H:i:s'))));
        });
    }

    /** Akun yang terakhir mengubah status antrean (petugas/admin). */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diubah_oleh', 'akun_id');
    }

    /**
     * Antrean berstatus akhir tanpa pencatat diisi petugas puskesmasnya (akun PETUGAS dengan ID terkecil).
     * Dipakai untuk data lama dan data dummy historis; antrean baru dicatat saat statusnya diubah.
     */
    public static function fillMissingChangerWithOfficer(): int
    {
        return DB::update(
            "UPDATE antrean SET diubah_oleh = (
                SELECT MIN(ak.akun_id) FROM akun ak
                JOIN jadwal j ON j.puskesmas_id = ak.puskesmas_id
                WHERE j.jadwal_id = antrean.jadwal_id AND ak.role = 'PETUGAS'
             )
             WHERE diubah_oleh IS NULL AND status_antrean IN ('COMPLETED', 'CANCELLED')"
        );
    }

    /** ID akun petugas puskesmas tempat jadwal antrean ini berada (untuk simulator). */
    public function officerId(): ?int
    {
        $id = User::query()->where('role', 'PETUGAS')->where('puskesmas_id', $this->schedule?->puskesmas_id)->min('akun_id');

        return $id ? (int) $id : null;
    }

    public static function overlappingActiveFor(int $accountId, Schedule $schedule, string $date): ?self
    {
        return self::query()
            ->active()
            ->where('akun_id', $accountId)
            ->whereDate('tanggal_daftar', $date)
            ->whereHas('schedule', fn (Builder $query) => $query
                ->where('jam_buka', '<', $schedule->jam_tutup)
                ->where('jam_tutup', '>', $schedule->jam_buka))
            ->with('schedule.puskesmas', 'schedule.service')
            ->first();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'akun_id', 'akun_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class, 'jadwal_id', 'jadwal_id');
    }
}
