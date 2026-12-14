<?php

namespace App\Models\Concerns;

use Carbon\Carbon;

/**
 * Jadwal berlaku promo (Paket Tiket & Free Gift).
 *
 * Kolom: is_active, start_date, end_date, days ("1,2,3" ISO Senin=1..Minggu=7),
 * start_time, end_time. Kolom kosong = tidak dibatasi.
 */
trait HasPromoSchedule
{
    public const DAY_NAMES = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];

    public const SCHEDULE_FIELDS = ['start_date', 'end_date', 'days', 'start_time', 'end_time'];

    /** Rule validasi field jadwal, untuk digabung di controller. */
    public static function scheduleRules(): array
    {
        return [
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'days' => 'nullable|array',
            'days.*' => 'integer|between:1,7',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i|required_with:start_time',
        ];
    }

    /** Ubah input form jadwal menjadi nilai kolom. */
    public static function scheduleAttributes(array $input): array
    {
        $days = collect($input['days'] ?? [])->map(fn($d) => (int) $d)->unique()->sort()->values();

        return [
            'start_date' => $input['start_date'] ?? null,
            'end_date' => $input['end_date'] ?? null,
            // Semua hari dicentang / tidak ada yang dicentang = setiap hari
            'days' => $days->isEmpty() || $days->count() === 7 ? null : $days->implode(','),
            'start_time' => !empty($input['start_time']) ? $input['start_time'] : null,
            'end_time' => !empty($input['start_time']) && !empty($input['end_time']) ? $input['end_time'] : null,
        ];
    }

    /** @return int[] hari berlaku; kosong = setiap hari */
    public function getDayListAttribute(): array
    {
        return $this->days ? array_map('intval', explode(',', $this->days)) : [];
    }

    /** Aktif DAN masuk jadwal pada waktu $at. */
    public function isAvailableAt(?Carbon $at = null): bool
    {
        return $this->is_active && $this->scheduleStatus($at) === 'running';
    }

    /**
     * Status jadwal, tanpa melihat is_active:
     * running | scheduled (belum mulai) | ended (sudah lewat) | off_hours (di luar hari/jam)
     */
    public function scheduleStatus(?Carbon $at = null): string
    {
        $at = $at ?? now();
        $today = $at->toDateString();

        if ($this->end_date && $today > Carbon::parse($this->end_date)->toDateString()) {
            return 'ended';
        }
        if ($this->start_date && $today < Carbon::parse($this->start_date)->toDateString()) {
            return 'scheduled';
        }
        if ($this->day_list && !in_array($at->isoWeekday(), $this->day_list, true)) {
            return 'off_hours';
        }
        if ($this->start_time && $this->end_time) {
            $time = $at->format('H:i:s');
            $start = Carbon::parse($this->start_time)->format('H:i:s');
            $end = Carbon::parse($this->end_time)->format('H:i:s');
            // Mendukung jam lewat tengah malam, mis. 20:00 - 02:00
            $inWindow = $start <= $end ? ($time >= $start && $time <= $end) : ($time >= $start || $time <= $end);
            if (!$inWindow) {
                return 'off_hours';
            }
        }

        return 'running';
    }

    /** Ringkasan jadwal untuk ditampilkan, mis. "01 Des 2026 - 31 Des 2026 · Sab, Min · 10:00-14:00". */
    public function scheduleLabel(): string
    {
        $parts = [];

        if ($this->start_date || $this->end_date) {
            $start = $this->start_date ? Carbon::parse($this->start_date)->translatedFormat('d M Y') : '…';
            $end = $this->end_date ? Carbon::parse($this->end_date)->translatedFormat('d M Y') : '…';
            $parts[] = "$start - $end";
        }
        if ($this->day_list) {
            $parts[] = collect($this->day_list)->map(fn($d) => self::DAY_NAMES[$d] ?? $d)->implode(', ');
        }
        if ($this->start_time && $this->end_time) {
            $parts[] = Carbon::parse($this->start_time)->format('H:i') . '-' . Carbon::parse($this->end_time)->format('H:i');
        }

        return $parts ? implode(' · ', $parts) : 'Setiap hari';
    }
}
