<?php

namespace App\Http\Controllers;

use Exception;
use Carbon\Carbon;
use App\Models\Ticket;
use App\Models\Counter;
use App\Models\Transaction;
use Illuminate\Support\Str;
use App\Models\CashierShift;
use App\Models\FreeGiftRule;
use App\Models\IssuedTicket;
use Illuminate\Http\Request;
use App\Models\TicketPackage;
use App\Models\TransactionDetail;
use Illuminate\Support\Facades\DB;
use App\Models\DailyTicketSequence;
use App\Models\TransactionFreeGift;
use App\Services\FreeGiftCalculator;
use App\Exceptions\PosShiftException;
use App\Http\Middleware\IdentifyPosDevice;
use Illuminate\Support\Facades\Validator;
use charlieuki\ReceiptPrinter\ReceiptPrinter;
use Illuminate\Validation\ValidationException;

use Illuminate\Support\Facades\Cache;

class TransactionController extends Controller
{
    /**
     * Shift hari ini milik kasir yang login. Selalu dibaca dari database, bukan
     * session: login ulang mengosongkan session sehingga transaksi tersimpan tanpa shift.
     */
    private function todayShift(): ?CashierShift
    {
        return CashierShift::where('user_id', auth()->id())
            ->whereDate('opened_at', Carbon::today())
            ->latest()
            ->first();
    }

    private function deviceId(): string
    {
        return (string) request()->attributes->get(IdentifyPosDevice::COOKIE);
    }

    private function usedOnOtherDevice(CashierShift $shift): bool
    {
        return $shift->device_id !== null && $shift->device_id !== $this->deviceId();
    }

    /**
     * Shift yang boleh menerima transaksi dari halaman ini.
     *
     * @throws PosShiftException kalau shift tidak ada/ditutup, halaman milik shift lain, atau beda komputer
     */
    private function shiftForSale(Request $request): CashierShift
    {
        $shift = $this->todayShift();

        if (!$shift) {
            throw new PosShiftException('Shift hari ini belum dibuka. Muat ulang halaman untuk membuka shift.');
        }
        if ($shift->status !== 'open') {
            throw new PosShiftException('Shift sudah ditutup. Transaksi tidak disimpan.');
        }
        // Halaman dibuka oleh akun/shift lain (ganti akun di tab lain, halaman kemarin, dsb.)
        if ((int) $request->input('shift_id') !== (int) $shift->id) {
            throw new PosShiftException('Halaman ini bukan milik shift yang sedang aktif. Muat ulang halaman, lalu ulangi pembayaran.');
        }
        if ($this->usedOnOtherDevice($shift)) {
            throw new PosShiftException('Shift ini sedang dipakai di komputer lain. Transaksi tidak disimpan.');
        }

        return $shift;
    }

    private function shiftError(Request $request, string $message)
    {
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['status' => 'error', 'message' => $message, 'reload' => true], 409);
        }

        return redirect()->route('transaction')->with('error', $message);
    }

    public function index()
    {
        $shift = $this->todayShift();

        if ($shift) {
            if ($shift->status !== 'open') {
                return redirect()->route('transaction.close');
            }
            if ($shift->device_id === null) {
                CashierShift::whereKey($shift->id)->whereNull('device_id')->update(['device_id' => $this->deviceId()]);
                $shift->refresh();
            }
            if ($this->usedOnOtherDevice($shift)) {
                return view('transaction.device-locked', compact('shift'));
            }
        } else {
            // belum ada shift hari ini → redirect untuk buka shift baru
            return redirect()->route('transaction.open-shift');
        }
        $fg = FreeGiftRule::with('wahanas')
            ->where('is_active', 1)
            ->get()
            ->map(function ($item) {
                $arr = $item->toArray();
                $arr['min_purchase'] = (int) $item->min_purchase;

                // Ambil list wahana (misalnya hanya nama & id)
                $arr['wahanas'] = $item->wahanas
                    ->map(function ($w) {
                        return [
                            'id' => $w->id,
                            'name' => $w->name,
                            'qty' => $w->pivot->qty, // kalau ada
                        ];
                    })
                    ->toArray();

                return $arr;
            })
            ->toArray();

        $draft = Transaction::where('payment_status', 'pending')
            ->where('user_id', auth()->user()->id)
            ->get()
            ->map(function ($item) {
                $arr = $item->toArray();
                $arr['total_item'] = count($item->details);
                $arr['created_at'] = $item->created_at->format('d-M-Y H:i');
                return $arr;
            })
            ->toArray();

        $ticket = Ticket::where('is_active', '1')
            ->get()
            ->map(function ($item) {
                $array = [
                    'type' => 'ticket',
                    'id' => $item->id,
                    'name' => $item->name,
                    'price' => $item->price,
                ];
                return $array;
            });

        $ticketPackage = TicketPackage::where('is_active', '1')
            ->get()
            ->filter(fn($item) => $item->isAvailableAt()) // sesuai jadwal promo
            ->values()
            ->map(function ($item) {
                $array = [
                    'type' => 'package',
                    'id' => $item->id,
                    'name' => $item->name,
                    'price' => $item->price,
                    'detail' => $item->wahanas
                        ->map(function ($wahana) {
                            return [
                                'name' => $wahana->name,
                                'qty' => $wahana->pivot->qty,
                            ];
                        })
                        ->toArray(),
                ];
                return $array;
            });

        $combined = $ticket->concat($ticketPackage);

        return view('transaction.index', compact('combined', 'draft', 'fg', 'shift'));
    }
    public function checkFree(Request $request, $totalHarga)
    {
        // Kasir mengirim isi keranjang (?cart=[...]) agar promo beli X gratis Y bisa dihitung.
        // Tanpa cart, tetap hitung rule minimal transaksi dari total saja.
        $orderList = json_decode($request->query('cart', ''), true);
        if (!is_array($orderList)) {
            $orderList = [['id' => 0, 'type' => 'ticket', 'price' => (float) $totalHarga, 'qty' => 1]];
        }

        return response()->json(app(FreeGiftCalculator::class)->calculate($orderList));
    }

    /** Nama paket di order list yang nonaktif / di luar jadwal promo. */
    private function unavailablePackages(array $orderList): array
    {
        $ids = collect($orderList)->where('type', 'package')->pluck('id')->map(fn($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return [];
        }

        return TicketPackage::whereIn('id', $ids)
            ->get()
            ->reject(fn($p) => $p->isAvailableAt())
            ->pluck('name')
            ->all();
    }

    /**
     * Simpan free gift transaksi. Dihitung ulang dari order list di server,
     * bukan dari data free_rule kiriman browser.
     */
    private function saveFreeGifts(Transaction $transaction, array $orderList): void
    {
        $calc = app(FreeGiftCalculator::class)->calculate($orderList);

        foreach ($calc['free_gifts'] as $item) {
            $isBuyGet = ($item['type'] ?? null) === FreeGiftRule::TYPE_BUY_GET;
            TransactionFreeGift::create([
                'transaction_id' => $transaction->id,
                'free_gift_rule_id' => $item['rule_id'],
                'ticket_id' => $isBuyGet && $item['item_type'] === 'ticket' ? $item['item_id'] : null,
                'ticket_package_id' => $isBuyGet && $item['item_type'] === 'package' ? $item['item_id'] : null,
                'quantity' => $item['multiple'],
                'is_claim' => true,
                'claimed_at' => now(),
            ]);
        }
    }
    public function getDetail($id)
    {
        $data = Transaction::findOrFail($id)
            ->details()
            ->get()
            ->map(function ($item) {
                if (isset($item->ticket_id)) {
                    $id = $item->ticket_id;
                    $type = 'ticket';
                    $name = $item->ticket->name;
                }
                if (isset($item->ticket_package_id)) {
                    $id = $item->ticket_package_id;
                    $type = 'package';
                    $name = $item->ticketPackage->name;
                }
                $array = [
                    'id' => (string) $id,
                    'name' => $name,
                    'type' => $type,
                    'price' => (int) $item->price_each,
                    'qty' => $item->quantity,
                ];
                return $array;
            });

        return response()->json($data);
    }
    public function store(Request $request)
    {
        // dd($request->input());

        if ($request->input('draft') == 'true') {
            $rules = [
                'total' => 'required|numeric',
                'order_list' => 'required|string',
                'free_rule' => 'nullable|string',
                'draft' => 'required',
                'transaction_id' => 'nullable',
            ];
            $payment_status = 'pending';
        } else {
            $rules = [
                'payment_type' => 'required|in:cash,noncash',
                'total' => 'required|numeric',
                'order_list' => 'required|string',
                'free_rule' => 'nullable|string',
                'amount_given' => 'nullable|numeric',
                'noncash_method' => 'nullable|string',
                'noncash_channel' => 'nullable|string',
            ];
            $payment_status = 'paid';
        }

        // Jalankan validasi manual
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return back()
                ->withErrors($validator) // kirim error ke session
                ->withInput() // biar value lama tetap terisi
                ->with('error', 'Data tidak valid, periksa kembali input Anda.');
        }

        $orderList = json_decode($request->order_list, true);

        if (!is_array($orderList) || count($orderList) === 0) {
            return back()->with('error', 'Daftar order kosong.');
        }

        try {
            $shift = $this->shiftForSale($request);
        } catch (PosShiftException $e) {
            return $this->shiftError($request, $e->getMessage());
        }

        // Paket promo harus masih berlaku saat dibayar (halaman POS bisa terbuka lama)
        if ($request->input('draft') != 'true') {
            $expired = $this->unavailablePackages($orderList);
            if ($expired) {
                $msg = 'Promo paket sudah tidak berlaku: ' . implode(', ', $expired) . '. Hapus dari keranjang lalu muat ulang halaman.';
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return back()->with('error', $msg);
            }
        }

        // --- LAPIS 2: Backend Atomic Lock ---
        // Kunci berdasarkan User ID (atau kombinasi shift ID)
        // Format key: 'transaction_lock_USERID'
        $lockKey = 'transaction_lock_' . auth()->user()->id;

        // Coba dapatkan lock selama 5 detik
        $lock = Cache::lock($lockKey, 5);

        if (!$lock->get()) {
            // Jika lock sedang aktif (user sudah submit < 5 detik lalu)
            // Langsung tolak request
            $msg = 'Transaksi sedang diproses. Mohon tunggu sebentar.';
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $msg], 429);
            }
            return back()->with('error', $msg);
        }

        DB::beginTransaction();
        try {
            $dataTransaction = [
                'transaction_code' => uniqid(),
                'payment_status' => $payment_status,
                'payment_type' => $request->payment_type ?? null,
                'amount_given' => $request->amount_given ?? null,
                'noncash_method' => $request->noncash_method ?? null,
                'noncash_channel' => $request->noncash_channel ?? null,
                'total_amount' => $request->total,
                'user_id' => auth()->user()->id,
                'cashier_shift_id' => $shift->id,
                'paid_at' => now(),
            ];
            if ($request->input('transaction_id')) {
                // Hanya pending milik kasir ini; transaksi lunas tidak boleh tertimpa
                $transaction = Transaction::where('id', $request->input('transaction_id'))
                    ->where('user_id', auth()->id())
                    ->where('payment_status', 'pending')
                    ->lockForUpdate()
                    ->first();
                if (!$transaction) {
                    throw new Exception('Transaksi pending ini sudah dibayar atau dihapus. Cek Sales Revenue sebelum mengulang pembayaran.');
                }
                $transaction->update($dataTransaction);

                // hapus detail lama
                $transaction->details()->delete();

                $transaction->freeGifts()->delete();
            } else {
                $transaction = Transaction::create($dataTransaction);
            }

            // Simpan detail order
            foreach ($orderList as $item) {
                $isPackage = $item['type'] === 'package';

                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'ticket_id' => $isPackage ? null : $item['id'],
                    'ticket_package_id' => $isPackage ? $item['id'] : null,
                    'quantity' => $item['qty'],
                    'price_each' => $item['price'],
                    'subtotal' => $item['price'] * $item['qty'],
                ]);
            }

            $this->saveFreeGifts($transaction, $orderList);
            if ($payment_status === 'paid') {
                // Satu paket dengan transaksinya: gagal terbit tiket = pembayaran ikut batal
                $this->generateIssuedTickets($transaction);
            }
            DB::commit();
            $lock->release(); // Lepaskan lock jika berhasil

            if ($request->input('draft') == 'true') {
                // Draft: always redirect back (form submit)
                return back()->with('success', 'Transaksi berhasil disimpan');
            } else {
                // AJAX request from POS index page → return JSON so page doesn't reload
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 'ok', 'id' => $transaction->id]);
                }

                // Normal (direct) form submit → redirect as before
                return redirect()->route('transaction.view', $transaction->id)->with('success', 'Transaksi berhasil disimpan.');
            }
        } catch (\Exception $e) {
            DB::rollBack();
            $lock->release(); // Lepaskan lock jika gagal

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
            }
            return back()->with('error', 'Gagal menyimpan transaksi: ' . $e->getMessage());
        }
    }

    // Render the view partial for AJAX modal injection (no layout)
    public function viewPartial($id)
    {
        $data = Transaction::with(['details', 'freeGifts'])
            ->where('payment_status', 'paid')
            ->where('id', $id)
            ->firstOrFail();

        $ticket = IssuedTicket::where('transaction_id', $id)->get();

        return view('transaction.view-partial', compact('data', 'ticket'));
    }
    public function view($id)
    {
        $data = Transaction::with(['details', 'freeGifts'])
            ->where('payment_status', 'paid')
            ->where('id', $id)
            ->firstOrFail();

        // Ambil semua ID dari transaction_details
        $detailIds = $data->details->pluck('id');

        // Ambil semua rule_id dari free_gifts (bukan id row tabel relasi)
        $ruleIds = $data->freeGifts->pluck('free_gift_rule_id');

        // Cari tiket berdasarkan detail_id ATAU free_gift_rule_id
        $ticket = IssuedTicket::where('transaction_id', $id)->get();

        return view('transaction.view', compact('data', 'ticket'));
    }
    public function printBill(Request $request)
    {
        try {
            $transaction = Transaction::with('details')->where('id', $request->transaction_id)->where('payment_status', 'paid')->firstOrFail();

            // Skip server-side print when called from Web Bluetooth (browser already printed)
            if (!$request->input('_bt')) {
                $printer = new CustomReceiptPrinter();
                $printer->init(setting('connector_type'), setting('connector_descriptor'));
                $printer->printBill($transaction->details, $transaction->total_amount);
            }

            $transaction->bill_count_print += 1;
            $transaction->save();

            return response()->json(['status' => 'success']);
        } catch (Exception $e) {
            return response()->json(
                [
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ],
                500,
            );
        }
    }
    public function printTicket(Request $request)
    {
        try {
            $data = IssuedTicket::findOrFail($request->id);

            // Skip server-side print when called from Web Bluetooth
            if (!$request->input('_bt')) {
                $printer = new CustomReceiptPrinter();
                $printer->init(setting('connector_type'), setting('connector_descriptor'));
                $printer->printTicket($data);
            }

            $data->count_print += 1;
            $data->last_printed_at = now();
            $data->save();

            return response()->json(['status' => 'success']);
        } catch (\Exception $e) {
            return response()->json(
                [
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ],
                500,
            );
        }
    }
    public function printTicketAll(Request $request)
    {
        try {
            $tickets = IssuedTicket::where('transaction_id', $request->transaction_id)->get();

            // Skip server-side print when called from Web Bluetooth
            if (!$request->input('_bt')) {
                $printer = new CustomReceiptPrinter();
                $printer->init(setting('connector_type'), setting('connector_descriptor'));
                $printer->printTicketAll($tickets);
            } elseif ($request->filled('ticket_ids')) {
                // Web Bluetooth path reports exactly which tickets actually made it
                // out of the printer — only flag those, not the whole transaction,
                // so tickets that failed to print stay reprintable.
                $printedIds = collect($request->input('ticket_ids'))->map(fn($id) => (int) $id);
                $tickets = $tickets->whereIn('id', $printedIds);
            }

            foreach ($tickets as $r) {
                $r->count_print += 1;
                $r->last_printed_at = now();
                $r->save();
            }

            return response()->json(['status' => 'success']);
        } catch (Exception $e) {
            return response()->json(
                [
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ],
                500,
            );
        }
    }
    public function generateIssuedTickets($transaction)
    {
        // dd($transaction->freeGifts);

        foreach ($transaction->freeGifts as $fg) {
            // Beli X gratis Y: tiket gratis = produk yang sama dengan yang dibeli
            if ($fg->ticket_id) {
                $freeTicket = Ticket::find($fg->ticket_id);
                if (!$freeTicket) {
                    continue;
                }
                for ($k = 0; $k < $fg->quantity; $k++) {
                    IssuedTicket::create([
                        'transaction_id' => $transaction->id,
                        'free_gift_rule_id' => $fg->free_gift_rule_id,
                        'ticket_id' => $freeTicket->id,
                        'wahana_id' => $freeTicket->wahana_id,
                        'ticket_code' => $this->generateUniqueTicketCode($freeTicket->wahana_id),
                    ]);
                }
                continue;
            }

            if ($fg->ticket_package_id) {
                $freePackage = TicketPackage::with('wahanas')->find($fg->ticket_package_id);
                if (!$freePackage) {
                    continue;
                }
                foreach ($freePackage->wahanas as $wahana) {
                    $totalTickets = $fg->quantity * $wahana->pivot->qty;
                    for ($k = 0; $k < $totalTickets; $k++) {
                        IssuedTicket::create([
                            'transaction_id' => $transaction->id,
                            'free_gift_rule_id' => $fg->free_gift_rule_id,
                            'ticket_package_id' => $freePackage->id,
                            'wahana_id' => $wahana->id,
                            'ticket_code' => $this->generateUniqueTicketCode($wahana->id),
                        ]);
                    }
                }
                continue;
            }

            if (!$fg->freeGiftRule) {
                continue;
            }
            $wahanas = $fg->freeGiftRule->wahanas;
            foreach ($wahanas as $r) {
                $totalTickets = $fg->quantity * $r->pivot->qty;

                for ($k = 0; $k < $totalTickets; $k++) {
                    $ticketCode = $this->generateUniqueTicketCode($r->id);
                    IssuedTicket::create([
                        'transaction_id' => $transaction->id,
                        'free_gift_rule_id' => $fg->free_gift_rule_id,
                        'wahana_id' => $r->id,
                        'ticket_code' => $ticketCode,
                    ]);
                }
            }
        }

        foreach ($transaction->details as $detail) {
            if (isset($detail->ticket_id)) {
                for ($i = 0; $i < $detail->quantity; $i++) {
                    $ticketCode = $this->generateUniqueTicketCode($detail->ticket->wahana_id);
                    IssuedTicket::create([
                        'transaction_id' => $transaction->id,
                        'transaction_detail_id' => $detail->id,
                        'ticket_id' => $detail->ticket_id,
                        'ticket_package_id' => null,
                        'wahana_id' => $detail->ticket->wahana_id,
                        'ticket_code' => $ticketCode,
                    ]);
                }
            }

            if (isset($detail->ticket_package_id)) {
                // Ambil paket dan relasi wahananya
                $package = TicketPackage::with('wahanas')->find($detail->ticket_package_id);
                if (!$package) {
                    continue;
                }

                foreach ($package->wahanas as $wahana) {
                    // Setiap wahana, buat tiket sebanyak qty
                    for ($i = 0; $i < $detail->quantity; $i++) {
                        for ($j = 0; $j < $wahana->pivot->qty; $j++) {
                            $ticketCode = $this->generateUniqueTicketCode($wahana->id);
                            IssuedTicket::create([
                                'transaction_id' => $transaction->id,
                                'transaction_detail_id' => $detail->id,
                                'ticket_id' => null,
                                'ticket_package_id' => $detail->ticket_package_id,
                                'wahana_id' => $wahana->id,
                                'ticket_code' => $ticketCode,
                            ]);
                        }
                    }
                }
            }
        }
    }

    private function generateUniqueTicketCode($wahanaId)
    {
        $today = Carbon::today()->toDateString(); // '2025-07-10'

        return DB::transaction(function () use ($wahanaId, $today) {
            // Lock baris kombinasi wahana_id + tanggal untuk hindari race condition
            $sequence = DailyTicketSequence::where('wahana_id', $wahanaId)->where('date', $today)->lockForUpdate()->first();

            if (!$sequence) {
                $sequence = DailyTicketSequence::create([
                    'wahana_id' => $wahanaId,
                    'date' => $today,
                    'last_number' => 1,
                ]);
            } else {
                $sequence->last_number += 1;
                $sequence->save();
            }

            $random1 = strtoupper(Str::random(4));
            $random2 = strtoupper(Str::random(4));
            $number = str_pad($sequence->last_number, 4, '0', STR_PAD_LEFT);

            return "BIE-{$random1}{$number}{$random2}";
        });
    }

    public function openShift()
    {
        $shift = $this->todayShift();

        if ($shift) {
            if ($shift->status === 'open') {
                return redirect()->route('transaction')->with('error', 'Shift anda sudah terbuat');
            }

            // Kalau sudah ada shift tapi status closed → larang
            abort(403, 'Shift hari ini sudah ditutup.');
        }

        $counter = Counter::where('is_active', 1)->get();
        // counter_id => nama kasir yang sedang memakainya
        $usedCounters = CashierShift::with('user')
            ->where('status', 'open')
            ->whereDate('opened_at', Carbon::today())
            ->get()
            ->mapWithKeys(fn($s) => [$s->counter_id => $s->user->name ?? '-']);

        return view('transaction.open-shift', compact('counter', 'usedCounters'));
    }

    /** Pindahkan shift ke komputer ini, dengan PIN SPV. */
    public function takeOver(Request $request)
    {
        $request->validate(['spv_code' => 'required|string']);

        if (!\App\Models\User::where('spv_pin', $request->spv_code)->exists()) {
            return redirect()->route('transaction')->with('error', 'PIN SPV salah!');
        }

        $shift = $this->todayShift();
        if ($shift && $shift->status === 'open') {
            $shift->update(['device_id' => $this->deviceId()]);
        }

        return redirect()->route('transaction');
    }

    public function closeShift()
    {
        $shift = $this->todayShift();

        // Belum buka, sudah tutup, atau dipakai komputer lain → halaman kasir yang mengarahkan
        if (!$shift || $shift->status !== 'open' || $this->usedOnOtherDevice($shift)) {
            return redirect()->route('transaction');
        }
        $shiftId = $shift->id;

        $transaction = Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'paid')->get();
        $totalCash = $transaction->where('payment_type', 'cash')->sum('total_amount');
        $totalNonCash = $transaction->where('payment_type', 'noncash')->sum('total_amount');
        $grandTotal = $transaction->sum('total_amount');

        $system_balance = $shift->opening_balance + $totalCash;

        $byMethod = $transaction->where('payment_type', 'noncash')->groupBy('noncash_method')->map(fn($rows) => $rows->sum('total_amount'))->toArray();
        $byChannel = $transaction->where('payment_type', 'noncash')->groupBy('noncash_channel')->map(fn($rows) => $rows->sum('total_amount'))->toArray();

        $counter = Counter::where('is_active', 1)->get();

        return view('transaction.close-shift', compact('counter', 'shift', 'system_balance', 'totalCash', 'totalNonCash', 'grandTotal', 'byMethod', 'byChannel'));
    }

    public function setOpenShift(Request $request)
    {
        try {
            $rules = [
                'counter_id' => 'required|exists:counters,id',
                'opening_balance' => 'required|numeric|min:0',
            ];

            $data = $request->validate($rules);

            $data['user_id'] = auth()->user()->id;
            $data['opened_at'] = now();
            $data['device_id'] = $this->deviceId();

            // Lock: dua kasir yang klik bersamaan tidak boleh mendapat counter yang sama
            $error = Cache::lock('open_shift', 10)->block(5, function () use ($data) {
                if ($this->todayShift()) {
                    return 'Akun ini sudah membuka shift hari ini.';
                }

                $taken = CashierShift::with('user')
                    ->where('counter_id', $data['counter_id'])
                    ->where('status', 'open')
                    ->whereDate('opened_at', Carbon::today())
                    ->first();
                if ($taken) {
                    return 'Counter ini sedang dipakai ' . ($taken->user->name ?? 'kasir lain') . '. Pilih counter lain.';
                }

                CashierShift::create($data);
                return null;
            });
            if ($error) {
                return redirect()->route('transaction')->with('error', $error);
            }
            $msg = 'Cashier Shift saved successfully';

            return redirect()->route('transaction')->with('success', $msg);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }
    public function setCloseShift(Request $request)
    {
        $isAjax = $request->ajax() || $request->wantsJson();

        try {
            $rules = [
                'cashier_shift_id' => 'required|exists:cashier_shifts,id',
                'closing_balance' => 'required',
                'notes' => 'nullable',
            ];

            $data = $request->validate($rules);

            $shift = CashierShift::findOrFail($data['cashier_shift_id']);

            if ((int) $shift->user_id !== (int) auth()->id() || $this->usedOnOtherDevice($shift)) {
                return $this->shiftError($request, 'Shift ini milik akun atau komputer lain, tidak bisa ditutup dari sini.');
            }

            if ($shift->closed_at) {
                $msg = 'Shift ini sudah ditutup sebelumnya.';
                return $isAjax ? response()->json(['status' => 'error', 'message' => $msg], 422) : back()->with('error', $msg);
            }

            $closing_balance = (int) preg_replace('/[^\d]/', '', $request->closing_balance);
            // Dihitung di server, bukan kiriman browser, supaya selisih kas selalu benar
            $totalCash = Transaction::where('cashier_shift_id', $shift->id)
                ->where('payment_status', 'paid')
                ->where('payment_type', 'cash')
                ->sum('total_amount');
            $system_balance = (int) round($shift->opening_balance + $totalCash);
            $difference = $closing_balance - $system_balance;

            $shift->closing_balance = $closing_balance;
            $shift->system_balance = $system_balance;
            $shift->difference = $difference;
            $shift->status_balance = $difference > 0 ? 'surplus' : ($difference < 0 ? 'deficit' : 'balanced');
            $shift->notes = $request->notes;
            $shift->closed_at = now();
            $shift->status = 'closed';
            $shift->save();

            if ($isAjax) {
                return response()->json([
                    'status' => 'ok',
                    'redirect_url' => route('transaction.close'),
                ]);
            }

            return redirect()->route('transaction.close')->with('success', 'Cashier Shift closed successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $isAjax ? response()->json(['status' => 'error', 'message' => implode(' ', collect($e->errors())->flatten()->toArray())], 422) : back()->with('error', 'Validasi gagal.');
        } catch (\Exception $e) {
            return $isAjax ? response()->json(['status' => 'error', 'message' => $e->getMessage()], 500) : back()->with('error', $e->getMessage());
        }
    }

    public function wahanaSold()
    {
        $shiftId = $this->todayShift()?->id;

        $transactions = Transaction::with(['details.ticket.wahana', 'details.ticketPackage.wahanas'])
            ->where('cashier_shift_id', $shiftId)
            ->where('payment_status', 'paid')
            ->get();

        $wahanaCounts = [];

        foreach ($transactions as $t) {
            foreach ($t->details as $d) {
                if ($d->ticket_id && $d->ticket && $d->ticket->wahana) {
                    $name = $d->ticket->wahana->name;
                    $qty = $d->quantity;
                    if (!isset($wahanaCounts[$name])) {
                        $wahanaCounts[$name] = ['name' => $name, 'qty' => 0];
                    }
                    $wahanaCounts[$name]['qty'] += $qty;
                } elseif ($d->ticket_package_id && $d->ticketPackage) {
                    foreach ($d->ticketPackage->wahanas as $w) {
                        $name = $w->name;
                        // use pivot qty if exists to multiply package qty by contents
                        $wQty = isset($w->pivot->qty) ? $w->pivot->qty : 1;
                        $qty = $d->quantity * $wQty;

                        if (!isset($wahanaCounts[$name])) {
                            $wahanaCounts[$name] = ['name' => $name, 'qty' => 0];
                        }
                        $wahanaCounts[$name]['qty'] += $qty;
                    }
                }
            }
        }

        $wahanaCounts = array_values($wahanaCounts);
        usort($wahanaCounts, function ($a, $b) {
            return $b['qty'] <=> $a['qty'];
        });

        $top3 = array_slice($wahanaCounts, 0, 3);
        $all = $wahanaCounts;

        return response()->json([
            'status' => 'success',
            'top3' => $top3,
            'all' => $all,
        ]);
    }

    public function ticketSold()
    {
        $shiftId = $this->todayShift()?->id;

        // we need all details logic
        // but simple fetch group by
        $transactions = Transaction::with(['details.ticket', 'details.ticketPackage'])
            ->where('cashier_shift_id', $shiftId)
            ->where('payment_status', 'paid')
            ->get();

        $ticketCounts = [];

        foreach ($transactions as $t) {
            foreach ($t->details as $d) {
                $name = 'Ticket';
                if ($d->ticket_id && $d->ticket) {
                    $name = $d->ticket->name;
                } elseif ($d->ticket_package_id && $d->ticketPackage) {
                    $name = $d->ticketPackage->name;
                } else {
                    continue; // skip if invalid
                }

                if (!isset($ticketCounts[$name])) {
                    $ticketCounts[$name] = [
                        'name' => $name,
                        'qty' => 0,
                    ];
                }
                $ticketCounts[$name]['qty'] += $d->quantity;
            }
        }

        $ticketCounts = array_values($ticketCounts);
        usort($ticketCounts, function ($a, $b) {
            return $b['qty'] <=> $a['qty'];
        });

        $top3 = array_slice($ticketCounts, 0, 3);
        $all = $ticketCounts;

        return response()->json([
            'status' => 'success',
            'top3' => $top3,
            'all' => $all,
        ]);
    }

    public function salesRevenue(Request $request)
    {
        $shift = $this->todayShift();
        if (!$shift) {
            return redirect()->route('transaction');
        }
        $shiftId = $shift->id;

        // Tampilkan semua (paid + voided) lalu filter
        $query = Transaction::where('cashier_shift_id', $shiftId)->whereIn('payment_status', ['paid', 'voided']);

        // Filtering
        if ($request->has('filter') && $request->filter != '') {
            $filter = $request->filter;
            if ($filter == 'cash') {
                $query->where('payment_type', 'cash');
            } elseif ($filter == 'noncash') {
                $query->where('payment_type', 'noncash');
            } elseif ($filter == 'voided') {
                $query->where('payment_status', 'voided');
            } elseif (in_array($filter, ['qris', 'transfer', 'edc', 'lainnya'])) {
                $query->where('noncash_method', $filter);
            }
        }

        $transaction = $query->get();

        // Summary: hanya transaksi yang berhasil (bukan voided)
        $allTransactions = Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'paid')->get();

        $totalCash = $allTransactions->where('payment_type', 'cash')->sum('total_amount');
        $totalNonCash = $allTransactions->where('payment_type', 'noncash')->sum('total_amount');
        $grandTotal = $allTransactions->sum('total_amount');
        $totalVoided = Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'voided')->count();

        // Breakdown Non-Cash by Channel
        $nonCashBreakdown = $allTransactions->where('payment_type', 'noncash')->groupBy('noncash_channel')->map(fn($row) => $row->sum('total_amount'));

        return view('transaction.sales-revenue', compact('transaction', 'shift', 'totalCash', 'totalNonCash', 'grandTotal', 'nonCashBreakdown', 'totalVoided'));
    }
    public function getShiftData()
    {
        $shift = $this->todayShift();
        $shiftId = $shift?->id;

        if (!$shift) {
            return response()->json(['status' => 'error', 'message' => 'Shift not found.'], 404);
        }

        $allTx = Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'paid')->get();

        $totalCash = $allTx->where('payment_type', 'cash')->sum('total_amount');
        $totalNonCash = $allTx->where('payment_type', 'noncash')->sum('total_amount');
        $grandTotal = $allTx->sum('total_amount');

        $systemBalance = $shift->opening_balance + $totalCash;

        // Non-cash breakdown by method
        $byMethod = $allTx->where('payment_type', 'noncash')->groupBy('noncash_method')->map(fn($rows) => $rows->sum('total_amount'))->toArray();

        // Non-cash breakdown by channel
        $byChannel = $allTx->where('payment_type', 'noncash')->groupBy('noncash_channel')->map(fn($rows) => $rows->sum('total_amount'))->toArray();

        return response()->json([
            'shift' => [
                'id' => $shift->id,
                'opened_at' => $shift->opened_at ? \Carbon\Carbon::parse($shift->opened_at)->format('d M Y H:i') : '-',
                'opening_balance' => $shift->opening_balance,
                'status' => $shift->status,
                'cashier' => $shift->user->name ?? '-',
                'counter' => $shift->counter->name ?? '-',
            ],
            'system_balance' => $systemBalance,
            'total_cash' => $totalCash,
            'total_noncash' => $totalNonCash,
            'grand_total' => $grandTotal,
            'by_method' => $byMethod,
            'by_channel' => $byChannel,
        ]);
    }

    public function close()
    {
        $shift = CashierShift::where('user_id', auth()->id())->orderBy('id', 'desc')->first();
        $shiftId = $shift?->id;

        $allTx = $shift ? \App\Models\Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'paid')->get() : collect();

        $totalCash = $allTx->where('payment_type', 'cash')->sum('total_amount');
        $totalNonCash = $allTx->where('payment_type', 'noncash')->sum('total_amount');
        $grandTotal = $allTx->sum('total_amount');

        $byMethod = $allTx->where('payment_type', 'noncash')->groupBy('noncash_method')->map(fn($r) => $r->sum('total_amount'))->toArray();
        $byChannel = $allTx->where('payment_type', 'noncash')->groupBy('noncash_channel')->map(fn($r) => $r->sum('total_amount'))->toArray();

        return view('transaction.close', compact('shift', 'totalCash', 'totalNonCash', 'grandTotal', 'byMethod', 'byChannel'));
    }

    public function reprintReceipt()
    {
        $shift = $this->todayShift();
        $shiftId = $shift?->id;
        $transaction = Transaction::where('cashier_shift_id', $shiftId)->where('payment_status', 'paid')->get();
        return view('transaction.reprint-receipt', compact('transaction', 'shift'));
    }
    public function reprint(Request $request)
    {
        try {
            $rules = [
                'id' => 'required|exists:transactions,id',
                'spv_code' => 'required',
            ];

            $data = $request->validate($rules);

            $spvUser = \App\Models\User::where('spv_pin', $data['spv_code'])->first();

            if (!$spvUser) {
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => 'PIN SPV salah!'], 422);
                }
                throw new \Exception('PIN SPV salah!');
            }

            // reset count_print semua tiket dari transaksi terkait
            IssuedTicket::where('transaction_id', $data['id'])->update(['count_print' => 0]);

            // reset bill count
            Transaction::where('id', $data['id'])->update(['bill_count_print' => 0]);

            if ($request->wantsJson()) {
                return response()->json(['status' => 'success', 'message' => 'Tiket dan struk berhasil di-reset.']);
            }
            return back()->with('success', 'Tickets berhasil di-reset dan siap di reprint');
        } catch (\Exception $e) {
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
            }
            return back()->with('error', $e->getMessage());
        }
    }
    public function voidTransaction(Request $request)
    {
        try {
            $data = $request->validate([
                'id' => 'required|exists:transactions,id',
                'spv_code' => 'required',
                'void_reason' => 'required|string|max:500',
            ]);

            $spvUser = \App\Models\User::where('spv_pin', $data['spv_code'])->first();
            if (!$spvUser) {
                return response()->json(['status' => 'error', 'message' => 'PIN SPV salah!'], 422);
            }

            $transaction = Transaction::where('id', $data['id'])->where('payment_status', 'paid')->firstOrFail();
            $transaction->payment_status = 'voided';
            $transaction->voided_at = now();
            $transaction->voided_by = $spvUser->id;
            $transaction->void_reason = $data['void_reason'];
            $transaction->save();

            return response()->json(['status' => 'ok', 'message' => 'Transaksi berhasil dibatalkan.']);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function deleteDraftTransaction($id)
    {
        try {
            $data = Transaction::where('id', $id)->where('payment_status', 'pending')->first();

            if (!$data) {
                return response()->json(
                    [
                        'status' => 'error',
                        'message' => 'Data not found!',
                    ],
                    404,
                ); // pakai 404
            }

            $data->delete();

            return response()->json(
                [
                    'status' => 'success',
                    'message' => 'Data deleted successfully',
                ],
                200,
            ); // pakai 200
        } catch (\Exception $e) {
            return response()->json(
                [
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ],
                500,
            ); // ini oke untuk error tak terduga
        }
    }

    /**
     * AJAX: Save current cart as a pending draft transaction.
     */
    public function saveDraft(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'total' => 'required|numeric',
            'order_list' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()->first()], 422);
        }

        $orderList = json_decode($request->order_list, true);

        if (!is_array($orderList) || count($orderList) === 0) {
            return response()->json(['status' => 'error', 'message' => 'Order list kosong.'], 422);
        }

        try {
            $shift = $this->shiftForSale($request);
        } catch (PosShiftException $e) {
            return $this->shiftError($request, $e->getMessage());
        }

        DB::beginTransaction();
        try {
            $dataTransaction = [
                'transaction_code' => uniqid(),
                'payment_status' => 'pending',
                'payment_type' => null,
                'total_amount' => $request->total,
                'user_id' => auth()->user()->id,
                'cashier_shift_id' => $shift->id,
                'paid_at' => null,
            ];

            // Update existing draft if transaction_id supplied
            if ($request->filled('transaction_id')) {
                $transaction = Transaction::where('id', $request->transaction_id)->where('user_id', auth()->id())->where('payment_status', 'pending')->firstOrFail();
                $transaction->update($dataTransaction);
                $transaction->details()->delete();
                $transaction->freeGifts()->delete();
            } else {
                $transaction = Transaction::create($dataTransaction);
            }

            foreach ($orderList as $item) {
                $isPackage = $item['type'] === 'package';
                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'ticket_id' => $isPackage ? null : $item['id'],
                    'ticket_package_id' => $isPackage ? $item['id'] : null,
                    'quantity' => $item['qty'],
                    'price_each' => $item['price'],
                    'subtotal' => $item['price'] * $item['qty'],
                ]);
            }

            $this->saveFreeGifts($transaction, $orderList);

            DB::commit();
            return response()->json(['status' => 'ok', 'id' => $transaction->id, 'message' => 'Draft tersimpan.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * AJAX: Return list of pending transactions for the current shift/user.
     */
    public function pendingList()
    {
        $shiftId = $this->todayShift()?->id;
        $list = Transaction::with('details')
            ->where('payment_status', 'pending')
            ->where('user_id', auth()->id())
            ->when($shiftId, fn($q) => $q->where('cashier_shift_id', $shiftId))
            ->latest()
            ->get()
            ->map(function ($t) {
                return [
                    'id' => $t->id,
                    'transaction_code' => $t->transaction_code,
                    'total_amount' => $t->total_amount,
                    'total_item' => $t->details->count(),
                    'created_at' => $t->created_at->format('d M Y H:i'),
                ];
            });

        return response()->json(['status' => 'ok', 'data' => $list]);
    }

    /**
     * AJAX: Return detail items of a pending transaction ready for localStorage.
     */
    public function pendingDetail($id)
    {
        $t = Transaction::with(['details.ticket', 'details.ticketPackage'])
            ->where('id', $id)
            ->where('payment_status', 'pending')
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $items = $t->details->map(function ($d) {
            $isPackage = $d->ticket_package_id !== null;
            $item = $isPackage ? $d->ticketPackage : $d->ticket;
            return [
                'id' => (string) ($item ? $item->id : $d->ticket_id ?? $d->ticket_package_id),
                'name' => $item ? $item->name : 'Unknown',
                'price' => (float) $d->price_each,
                'qty' => (int) $d->quantity,
                'type' => $isPackage ? 'package' : 'ticket',
            ];
        });

        return response()->json([
            'status' => 'ok',
            'transaction_id' => $t->id,
            'total' => $t->total_amount,
            'items' => $items,
        ]);
    }

    // {
    //     $sale_id = $request->input('sale_id');
    //     $q = Sale::findOrFail($sale_id);

    //     $user = Auth::user();
    //     $store_id = $user->store_id;
    //     $s = Store::find($store_id);
    //     // Set params
    //     $params = array(
    //         'nama' => $s->nama,
    //         'alamat' => $s->alamat,
    //         'nota' => $q->nota,
    //         'subtotal' => $q->total,
    //         'diskon' => $q->diskon,
    //         'grandtotal' => $q->grandtotal,
    //         'footer' => "Thank you for shopping!\n",
    //     );

    //     // Init printer
    //     $printer = new ReceiptPrinter;
    //     $printer->init(
    //         config('receiptprinter.connector_type'),
    //         config('receiptprinter.connector_descriptor')
    //     );

    //     // Print receipt
    //     $printer->printReceipt($params, $q->detailItem);
    // }
    // public function printBt($id)
    // {
    //     $q = Sale::findOrFail($id);

    //     $user = Auth::user();
    //     $store_id = $user->store_id;
    //     $s = Store::find($store_id);
    //     // Set params
    //     $params = array(
    //         'nama' => $s->nama,
    //         'alamat' => $s->alamat,
    //         'nota' => $q->nota,
    //         'subtotal' => $q->total,
    //         'diskon' => $q->diskon,
    //         'grandtotal' => $q->grandtotal,
    //         'footer' => "Thank you for shopping!",
    //     );

    //     // Init printer
    //     $printer = new ReceiptPrinter;
    //     $printer->init(
    //         config('receiptprinter.connector_type'),
    //         config('receiptprinter.connector_descriptor')
    //     );

    //     $html = $printer->printReceiptHtml($params, $q->detailItem);
    //     $data['printContent'] = $html;
    //     return view('sale.print-bt', $data);
    // }
}
