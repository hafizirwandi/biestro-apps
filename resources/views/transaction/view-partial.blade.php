<style>
    .cart-item {
        gap: 10px;
    }

    .cart-item>div {
        min-width: fit-content;
    }

    @media (max-width: 576px) {
        .cart-item {
            flex-direction: column;
            align-items: flex-start !important;
        }

        .cart-item .text-end {
            align-self: flex-end;
        }
    }

    .title-order {
        display: flex;
        flex-direction: row;
        justify-content: space-between;
    }

    .card-order {
        height: 45vh;
        overflow: scroll;
    }

    .card-order2 {
        height: 45vh;
        overflow: scroll;
    }

    .ticket-used {
        text-decoration-line: line-through;
    }

    a.ticket-used {
        pointer-events: none;
        opacity: 0.5;
        color: gray;
    }

    .underline {
        text-decoration: underline !important;
    }

    /* ── BT Printer Button (popup) ── */
    #btnConnectBT {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 7px 16px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.25s ease;
        border: 1.5px solid #dee2e6;
        background: #f8f9fa;
        color: #495057;
    }

    #btnConnectBT:hover {
        background: #e9ecef;
        border-color: #adb5bd;
    }

    #btnConnectBT.connected {
        background: rgba(40, 199, 111, 0.1);
        border-color: #28c76f;
        color: #1a9e57;
        box-shadow: 0 0 10px rgba(40, 199, 111, 0.2);
    }

    #btnConnectBT.connected:hover {
        background: rgba(40, 199, 111, 0.2);
    }

    #btnConnectBT .printer-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #adb5bd;
        flex-shrink: 0;
        transition: background 0.3s;
    }

    #btnConnectBT.connected .printer-dot {
        background: #28c76f;
        box-shadow: 0 0 0 0 rgba(40, 199, 111, 0.7);
        animation: printerPulse 1.8s infinite;
    }

    @keyframes printerPulse {
        0% {
            box-shadow: 0 0 0 0 rgba(40, 199, 111, 0.7);
        }

        70% {
            box-shadow: 0 0 0 6px rgba(40, 199, 111, 0);
        }

        100% {
            box-shadow: 0 0 0 0 rgba(40, 199, 111, 0);
        }
    }
</style>

{{-- Action buttons --}}
<div class="row mb-3">
    <div class="col-12 d-flex gap-2 flex-wrap align-items-center">
        <a href="javascript:;" onclick="confirmRePrint({{ $data->id }})" class="btn btn-sm btn-outline-primary">
            <i class="fas fa-redo me-1"></i> Re Print Ticket
        </a>

        <button id="btnConnectBT" onclick="connectBTPrinter()" title="Connect / Disconnect Bluetooth Printer">
            <span class="printer-dot" id="printerDot"></span>
            <i class="fas fa-bluetooth-b"></i>
            <span id="btnConnectBTLabel">Connect Printer</span>
        </button>

        <form id="reprint-form-{{ $data->id }}" method="post" action="{{ route('transaction.reprint') }}"
            style="display:none;">
            @csrf
            <input type="hidden" name="id" value="{{ $data->id }}">
            <input type="hidden" name="spv_code" id="spv-code-{{ $data->id }}">
        </form>
    </div>
</div>

<style>
    #btnConnectBT {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 7px 16px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.25s ease;
        border: 1.5px solid #dee2e6;
        background: #f8f9fa;
        color: #495057;
    }

    #btnConnectBT:hover {
        background: #e9ecef;
        border-color: #adb5bd;
    }

    #btnConnectBT.connected {
        background: rgba(40, 199, 111, 0.1);
        border-color: #28c76f;
        color: #1a9e57;
        box-shadow: 0 0 10px rgba(40, 199, 111, 0.2);
    }

    #btnConnectBT.connected:hover {
        background: rgba(40, 199, 111, 0.2);
    }

    #btnConnectBT .printer-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #adb5bd;
        border-radius: 50%;
        flex-shrink: 0;
        transition: background 0.3s;
    }

    #btnConnectBT.connected .printer-dot {
        background: #28c76f;
        box-shadow: 0 0 0 0 rgba(40, 199, 111, 0.7);
        animation: printerPulse 1.8s infinite;
    }

    @keyframes printerPulse {
        0% {
            box-shadow: 0 0 0 0 rgba(40, 199, 111, 0.7);
        }

        70% {
            box-shadow: 0 0 0 6px rgba(40, 199, 111, 0);
        }

        100% {
            box-shadow: 0 0 0 0 rgba(40, 199, 111, 0);
        }
    }
</style>

{{-- Order header --}}
<div class="row justify-content-center mb-2">
    <div class="col-12">
        <div class="title-order">
            <span>Order : {{ $data->paid_at }}</span>
            <strong>{{ $data->transaction_code }}</strong>
        </div>
    </div>
</div>

{{-- Order items & tickets --}}
<div class="row justify-content-center">

    {{-- Left: Bill items --}}
    <div class="col-md-8">
        <div class="shadow-sm border-top border-primary rounded-top border-5 card-order">
            <div class="cart-list mt-3 px-3">
                @foreach ($data->details as $r)
                    <div
                        class="cart-item d-flex justify-content-between align-items-center flex-wrap py-2 border-bottom order-item">
                        <div class="flex-grow-1">
                            <div class="fw-bold">
                                {{ $r->ticket_id != null ? $r->ticket->name : $r->ticketPackage->name }}</div>
                            <div class="text-muted small">x{{ $r->quantity }}</div>
                        </div>
                        <div class="text-end">
                            <div class="fw-bold">{{ format_rupiah($r->subtotal) }}</div>
                        </div>
                    </div>
                @endforeach
            </div>

            @foreach ($data->freeGifts as $r)
                <div class="mt-3 px-3 fw-bold underline">Free Voucher {{ $r->freeGiftRule?->name }}
                    x{{ $r->quantity }}</div>
                @php
                    // Beli X gratis Y: tampilkan produk gratisnya, bukan daftar wahana rule
                    $freeProduct = $r->ticket ?? $r->ticketPackage;
                    $wahanas = $freeProduct ? collect() : $r->freeGiftRule?->wahanas ?? collect();
                @endphp
                @if ($freeProduct)
                    <div class="cart-list px-3">
                        <div
                            class="cart-item d-flex justify-content-between align-items-center flex-wrap py-2 border-bottom order-item">
                            <div class="flex-grow-1">
                                <div class="fw-bold">{{ $freeProduct->name }}</div>
                                <div class="text-muted small">x{{ $r->quantity }}</div>
                            </div>
                            <div class="text-end">
                                <div class="fw-bold">Free</div>
                            </div>
                        </div>
                    </div>
                @endif
                @foreach ($wahanas as $w)
                    <div class="cart-list px-3">
                        <div
                            class="cart-item d-flex justify-content-between align-items-center flex-wrap py-2 border-bottom order-item">
                            <div class="flex-grow-1">
                                <div class="fw-bold">{{ $w->name }}</div>
                                <div class="text-muted small">{{ '@' . $w->pivot->qty }} x {{ $r->quantity }} =
                                    {{ $w->pivot->qty * $r->quantity }}</div>
                            </div>
                            <div class="text-end">
                                <div class="fw-bold">Free</div>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endforeach
        </div>

        <div class="shadow-sm p-2 py-3 mt-3 rounded">
            <div class="d-flex justify-content-between">
                <strong>TOTAL</strong>
                <span class="fw-bold">{{ format_rupiah($data->total_amount) }}</span>
            </div>
        </div>

        @php $isBillPrinted = $data->bill_count_print > 0; @endphp
        <button onclick="printBill(`{{ $data->id }}`)"
            class="btn btn-primary w-100 mt-3 {{ $isBillPrinted ? 'disabled' : '' }}" id="btnPrintBill"
            {{ $isBillPrinted ? 'disabled' : '' }}>
            @if ($isBillPrinted)
                <i class="fas fa-check me-1"></i> Sudah Dicetak
            @else
                <i class="fas fa-print me-1"></i> Print Bill
            @endif
        </button>
    </div>

    {{-- Right: Tickets --}}
    <div class="col-md-4">
        <div class="shadow-sm border-top border-primary rounded-top border-5 card-order">
            <div class="cart-list mt-3 px-3">
                @php $totalPrint = $ticket->where('count_print', 0)->count(); @endphp
                @foreach ($ticket as $r)
                    <div class="cart-item d-flex justify-content-between align-items-center flex-wrap py-2 border-bottom order-item"
                        data-id="{{ $r->id }}">
                        <div class="flex-grow-1">
                            <div class="fw-bold {{ $r->count_print != 0 ? 'ticket-used' : '' }}">{{ $r->ticket_code }}
                            </div>
                            <div class="text-muted small {{ $r->count_print != 0 ? 'ticket-used' : '' }}">
                                {{ $r->wahana->name }}</div>
                        </div>
                        <div>
                            <a href="javascript:;" onclick="printTicket(`{{ $r->id }}`, this)"
                                class="ms-3 btn-remove-order {{ $r->count_print != 0 ? 'ticket-used' : '' }}">
                                <i class="ti ti-printer ti-sm"></i>
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="shadow-sm p-2 py-3 mt-3 rounded">
            <div class="d-flex justify-content-between">
                <strong>TOTAL TICKET</strong>
                <span class="fw-bold">{{ count($ticket) }}</span>
            </div>
        </div>

        <button onclick="printTicketAll(`{{ $data->id }}`)" class="btn btn-primary w-100 mt-3"
            id="btnPrintTicketAll" {{ $totalPrint === 0 ? 'disabled' : '' }}>
            <i class="fas fa-print me-1"></i> Print Ticket
        </button>
    </div>
</div>

{{-- Supervisor reprint form (hidden) --}}
<script>
    // Re-init connect button state (injected dynamically, listeners already set on index page)
    (function syncPrinterBtn() {
        const btn = document.getElementById('btnConnectBT');
        const dot = document.getElementById('printerDot');
        const label = document.getElementById('btnConnectBTLabel');
        if (!btn) return;
        if (window.BTPrinter && window.BTPrinter.isConnected) {
            btn.classList.add('connected');
            if (dot) dot.classList.add('connected');
            if (label) label.textContent = 'Printer Connected ✓';
        } else {
            btn.classList.remove('connected');
            if (dot) dot.classList.remove('connected');
            if (label) label.textContent = 'Connect Printer';
        }
    })();
</script>
