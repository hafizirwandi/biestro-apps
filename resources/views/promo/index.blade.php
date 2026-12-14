@extends('layouts.main-layout.app')
@section('title', 'Promo')
@section('content')

    @php
        $statusBadge = [
            'running' => ['Berjalan', 'bg-label-success'],
            'off_hours' => ['Di luar hari/jam', 'bg-label-warning'],
            'scheduled' => ['Terjadwal', 'bg-label-info'],
            'ended' => ['Berakhir', 'bg-label-dark'],
            'inactive' => ['Nonaktif', 'bg-label-secondary'],
        ];
        $kindBadge = ['package' => 'bg-primary', 'min_purchase' => 'bg-info', 'buy_get' => 'bg-success'];
        $filter = fn($params) => route('promo', array_filter(array_merge(request()->only(['type', 'status']), $params)));
    @endphp

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <ul class="nav nav-pills flex-wrap gap-1">
            <li class="nav-item">
                <a class="nav-link {{ !request('type') ? 'active' : '' }}" href="{{ $filter(['type' => null]) }}">
                    Semua <span class="badge bg-label-secondary ms-1">{{ $counts['all'] }}</span>
                </a>
            </li>
            @foreach ($kinds as $key => $kind)
                <li class="nav-item">
                    <a class="nav-link {{ request('type') === $key ? 'active' : '' }}" href="{{ $filter(['type' => $key]) }}">
                        {{ $kind['label'] }} <span class="badge bg-label-secondary ms-1">{{ $counts[$key] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="d-flex gap-2">
            <select class="form-select" style="width: auto" onchange="location.href=this.value">
                <option value="{{ $filter(['status' => null]) }}">Semua status</option>
                @foreach ($statusBadge as $key => [$label])
                    <option value="{{ $filter(['status' => $key]) }}" @selected(request('status') === $key)>{{ $label }}</option>
                @endforeach
            </select>

            @canany(['ticket-package-create', 'free-gift-create'])
                <div class="dropdown">
                    <button class="btn btn-primary dropdown-toggle text-nowrap" data-bs-toggle="dropdown">
                        <i class="ti ti-plus ti-sm me-1"></i>Tambah Promo
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        @can('ticket-package-create')
                            <li><a class="dropdown-item" href="{{ route('ticket-package.create') }}">Paket Tiket</a></li>
                        @endcan
                        @can('free-gift-create')
                            <li><a class="dropdown-item" href="{{ route('free-gift.create', ['type' => 'min_purchase']) }}">Free Gift Min. Transaksi</a></li>
                            <li><a class="dropdown-item" href="{{ route('free-gift.create', ['type' => 'buy_get']) }}">Beli X Gratis Y</a></li>
                        @endcan
                    </ul>
                </div>
            @endcanany
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <div class="table-responsive">
                <table class="datatable table" data-order="[]">
                    <thead>
                        <tr>
                            <th>Aktif</th>
                            <th>Nama</th>
                            <th>Jenis</th>
                            <th style="width: 180px">Benefit</th>
                            <th>Harga / Syarat</th>
                            <th>Jadwal</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $r)
                            <tr>
                                <td>
                                    @can($r['perm'] . '-edit')
                                        <form method="post" action="{{ route('promo.toggle') }}">
                                            @csrf
                                            <input type="hidden" name="kind" value="{{ $r['kind'] }}">
                                            <input type="hidden" name="id" value="{{ $r['id'] }}">
                                            <div class="form-check form-switch mb-0">
                                                <input class="form-check-input" type="checkbox" role="switch"
                                                    title="{{ $r['is_active'] ? 'Nonaktifkan' : 'Aktifkan' }}"
                                                    @checked($r['is_active']) onchange="this.form.submit()">
                                            </div>
                                        </form>
                                    @else
                                        {!! isActive($r['is_active'] ? 1 : 0) !!}
                                    @endcan
                                </td>
                                <td>
                                    <div class="fw-bold">{{ $r['name'] }}</div>
                                    @if ($r['description'])
                                        <small class="text-muted">{{ \Illuminate\Support\Str::limit($r['description'], 60) }}</small>
                                    @endif
                                </td>
                                <td><span class="badge {{ $kindBadge[$r['kind']] }}">{{ $r['kind_label'] }}</span></td>
                                <td>
                                    <div style="display: flex; flex-direction:column; gap:5px">
                                        @foreach ($r['benefit'] as $b)
                                            <div class="badge bg-label-secondary text-start">{{ $b }}</div>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="text-nowrap">{{ $r['condition'] }}</td>
                                <td><small>{{ $r['schedule'] }}</small></td>
                                <td>
                                    <span class="badge {{ $statusBadge[$r['status']][1] }}">{{ $statusBadge[$r['status']][0] }}</span>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center">
                                        @can($r['perm'] . '-edit')
                                            <a href="{{ $r['edit_url'] }}" class="text-body" title="Edit">
                                                <i class="ti ti-edit ti-sm me-2"></i>
                                            </a>
                                        @endcan
                                        @can($r['perm'] . '-delete')
                                            <a href="javascript:;" class="text-body" title="Hapus"
                                                onclick="confirmDelete('{{ $r['kind'] }}-{{ $r['id'] }}')">
                                                <i class="ti ti-trash ti-sm me-2"></i>
                                            </a>
                                            <form id="delete-form-{{ $r['kind'] }}-{{ $r['id'] }}" method="post"
                                                action="{{ route('promo.destroy') }}" style="display: none;">
                                                @csrf
                                                @method('delete')
                                                <input type="hidden" name="kind" value="{{ $r['kind'] }}">
                                                <input type="hidden" name="id" value="{{ $r['id'] }}">
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <small class="text-muted d-block mt-3">
                Promo yang sudah pernah dipakai transaksi tidak bisa dihapus agar laporan tetap utuh — gunakan tombol
                Aktif untuk menonaktifkannya.
            </small>
        </div>
    </div>
@endsection
@section('script')
    <script>
        function confirmDelete(key) {
            Swal.fire({
                title: "Hapus promo?",
                text: "Promo yang sudah dipakai transaksi tidak bisa dihapus, nonaktifkan saja.",
                icon: "warning",
                customClass: {
                    confirmButton: 'btn btn-primary waves-effect waves-light',
                    cancelButton: 'btn btn-danger waves-effect waves-light',
                },
                buttonsStyling: false,
                showCancelButton: true,
                confirmButtonText: "Ya, hapus",
                cancelButtonText: "Batal"
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById(`delete-form-${key}`).submit();
                }
            });
        }
    </script>
@endsection
