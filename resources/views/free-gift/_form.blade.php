{{-- Field form free gift, dipakai create & edit. $data null saat create. --}}
@php
    $type = old('type', $data->type ?? request('type', 'min_purchase'));
    $selectedProducts = old('products', $selectedProducts ?? []);
@endphp
<div class="row">
    <div class="col-md-6">
        <div class="card mb-4">
            <div class="card-body">
                <div class="row">
                    <div class="col-12 mb-3">
                        <label class="form-label">Name</label>
                        <input type="text" name="name" class="form-control" value="{{ old('name', $data->name ?? '') }}"
                            placeholder="Enter Text" required />
                    </div>
                    <div class="col-12 mb-3">
                        <label class="form-label">Jenis Promo</label>
                        <select name="type" id="ruleType" class="form-select" required>
                            <option value="min_purchase" @selected($type == 'min_purchase')>Minimal Transaksi (dapat wahana gratis)</option>
                            <option value="buy_get" @selected($type == 'buy_get')>Beli X Gratis Y (produk yang sama)</option>
                        </select>
                    </div>
                </div>

                <fieldset id="minPurchaseFields" class="row">
                    <div class="col-12 mb-3">
                        <label class="form-label">Min Purchase</label>
                        <input type="text" name="min_purchase" value="{{ old('min_purchase', $data->min_purchase ?? '') }}"
                            class="form-control auto-numeric" placeholder="Enter Text" required />
                    </div>
                </fieldset>

                <fieldset id="buyGetFields" class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label">Beli (qty)</label>
                        <input type="number" min="1" name="buy_qty" value="{{ old('buy_qty', $data->buy_qty ?? 1) }}"
                            class="form-control" required />
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label">Gratis (qty)</label>
                        <input type="number" min="1" name="get_qty" value="{{ old('get_qty', $data->get_qty ?? 1) }}"
                            class="form-control" required />
                    </div>
                    <div class="col-12 mb-3">
                        <small class="text-muted">Contoh: Beli 1 Gratis 1 → beli 2 tiket A, dapat 2 tiket A gratis
                            (jika Multiple). Gratisnya selalu produk yang sama dengan yang dibeli.</small>
                    </div>
                </fieldset>

                <div class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label">Is Multiple</label>
                        <select name="is_multiple" class="form-select" required>
                            <option value="1" @selected(old('is_multiple', $data->is_multiple ?? 1) == 1)>Multiple</option>
                            <option value="0" @selected(old('is_multiple', $data->is_multiple ?? 1) == 0)>Not Multiple</option>
                        </select>
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label">Is Active</label>
                        <select name="is_active" class="form-select" required>
                            <option value="1" @selected(old('is_active', $data->is_active ?? 1) == 1)>Active</option>
                            <option value="0" @selected(old('is_active', $data->is_active ?? 1) == 0)>Not Active</option>
                        </select>
                    </div>
                </div>
                <div class="col-12 mb-3">
                    <label class="form-label">Description</label>
                    <textarea name="description" rows="5" class="form-control" placeholder="Enter Text">{{ old('description', $data->description ?? '') }}</textarea>
                </div>
                <div class="col-12">
                    <button type="submit" id="btnSubmit" class="btn btn-primary me-sm-3 me-1">Submit</button>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <fieldset id="wahanaSection">
            <button class="btn btn-secondary mb-3" id="addWahana">Add Wahana</button>
            <div id="listWahana" style="padding: 0"></div>
        </fieldset>

        <fieldset id="productSection">
            <div class="card mb-4">
                <div class="card-body">
                    <h6 class="mb-1">Produk yang ikut promo</h6>
                    <small class="text-muted d-block mb-3">Tidak dicentang sama sekali = berlaku untuk semua produk.</small>

                    @if ($tickets->count())
                        <div class="fw-bold small mb-2">Tiket</div>
                        @foreach ($tickets as $t)
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="products[]"
                                    id="product-ticket-{{ $t->id }}" value="ticket:{{ $t->id }}"
                                    @checked(in_array('ticket:' . $t->id, $selectedProducts))>
                                <label class="form-check-label" for="product-ticket-{{ $t->id }}">{{ $t->name }}</label>
                            </div>
                        @endforeach
                    @endif

                    @if ($packages->count())
                        <div class="fw-bold small mb-2 mt-3">Paket</div>
                        @foreach ($packages as $p)
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="products[]"
                                    id="product-package-{{ $p->id }}" value="package:{{ $p->id }}"
                                    @checked(in_array('package:' . $p->id, $selectedProducts))>
                                <label class="form-check-label" for="product-package-{{ $p->id }}">{{ $p->name }}</label>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </fieldset>

        @include('promo._schedule')
    </div>
</div>
