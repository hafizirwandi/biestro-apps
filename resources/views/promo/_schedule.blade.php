{{-- Jadwal berlaku promo. $data = model (TicketPackage / FreeGiftRule) atau null saat create. --}}
@php
    $fmtTime = fn($t) => $t ? \Carbon\Carbon::parse($t)->format('H:i') : '';
    $fmtDate = fn($d) => $d ? \Carbon\Carbon::parse($d)->format('Y-m-d') : '';
    $selectedDays = array_map('intval', old('days', $data?->day_list ?? []));
@endphp
<div class="card mb-4">
    <div class="card-body">
        <h6 class="mb-1">Jadwal Berlaku</h6>
        <small class="text-muted d-block mb-3">Kosongkan jika promo berlaku setiap saat. Di luar jadwal, promo
            otomatis tidak muncul / tidak dihitung di kasir.</small>
        <div class="row">
            <div class="col-6 mb-3">
                <label class="form-label">Tanggal Mulai</label>
                <input type="date" name="start_date" class="form-control"
                    value="{{ old('start_date', $fmtDate($data?->start_date)) }}">
            </div>
            <div class="col-6 mb-3">
                <label class="form-label">Tanggal Selesai</label>
                <input type="date" name="end_date" class="form-control"
                    value="{{ old('end_date', $fmtDate($data?->end_date)) }}">
            </div>
            <div class="col-12 mb-3">
                <label class="form-label d-block">Hari Berlaku <small class="text-muted">(tidak dicentang = setiap
                        hari)</small></label>
                @foreach (\App\Models\TicketPackage::DAY_NAMES as $num => $label)
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="checkbox" name="days[]" id="day-{{ $num }}"
                            value="{{ $num }}" @checked(in_array($num, $selectedDays, true))>
                        <label class="form-check-label" for="day-{{ $num }}">{{ $label }}</label>
                    </div>
                @endforeach
            </div>
            <div class="col-6 mb-3">
                <label class="form-label">Jam Mulai</label>
                <input type="time" name="start_time" class="form-control"
                    value="{{ old('start_time', $fmtTime($data?->start_time)) }}">
            </div>
            <div class="col-6 mb-3">
                <label class="form-label">Jam Selesai</label>
                <input type="time" name="end_time" class="form-control"
                    value="{{ old('end_time', $fmtTime($data?->end_time)) }}">
            </div>
        </div>
    </div>
</div>
