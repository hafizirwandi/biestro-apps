@extends('layouts.main-layout.app-transaction')
@section('title', 'Shift dipakai di komputer lain')
@section('content')
    <div class="row justify-content-center mt-5">
        <div class="col-md-6 col-lg-5">
            <div class="card">
                <div class="card-body p-4">
                    <h4 class="fw-bold mb-2">Shift ini sedang dipakai di komputer lain</h4>
                    <p class="mb-3">
                        Akun <strong>{{ auth()->user()->name }}</strong> sudah membuka shift
                        <strong>{{ $shift->counter->name ?? '-' }}</strong> di komputer lain.
                        Supaya penjualan antar kasa tidak tercampur, satu akun hanya bisa berjualan di satu komputer.
                    </p>
                    <a href="{{ route('logout') }}" class="btn btn-primary w-100 mb-4">Login dengan akun lain</a>

                    <form method="POST" action="{{ route('transaction.take-over') }}">
                        @csrf
                        <label class="form-label" for="spv_code">Komputer kasir memang diganti? Masukkan PIN SPV</label>
                        <input type="password" name="spv_code" id="spv_code" class="form-control mb-2" inputmode="numeric"
                            autocomplete="off" required>
                        <button type="submit" class="btn btn-outline-secondary w-100">Pindahkan shift ke komputer ini</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
