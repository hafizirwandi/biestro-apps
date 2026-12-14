<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Models\FreeGiftRule;
use App\Models\TicketPackage;
use Illuminate\Http\Request;
use App\Models\FreeGiftRuleItem;
use App\Models\FreeGiftRuleWahana;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FreeGiftRuleController extends Controller
{

    public function index()
    {
        // Daftar free gift kini ada di modul Promo
        return redirect()->route('promo');
    }
    public function create()
    {
        return view('free-gift.create', $this->productOptions());
    }
    public function edit($id)
    {
        $q = FreeGiftRule::with('items')->findOrFail($id);
        $data = $this->productOptions();
        $data['selectedWahanas'] = $q->wahanas->map(function ($item) {
            return [
                'wahana_id' => $item->id,
                'qty' => $item->pivot->qty,
            ];
        });
        $data['selectedProducts'] = $q->items->map(function ($item) {
            return $item->ticket_id ? 'ticket:' . $item->ticket_id : 'package:' . $item->ticket_package_id;
        })->values()->all();

        $data['data'] = $q;

        return view('free-gift.edit', $data);
    }

    /** Pilihan produk (tiket & paket) untuk promo beli X gratis Y. */
    private function productOptions(): array
    {
        return [
            'tickets' => Ticket::orderBy('name')->get(['id', 'name']),
            'packages' => TicketPackage::orderBy('name')->get(['id', 'name']),
        ];
    }

    public function saveOrUpdate(Request $request, $id = null)
    {
        DB::beginTransaction();
        try {
            $isBuyGet = $request->input('type') === FreeGiftRule::TYPE_BUY_GET;

            $rules = [
                'name' => 'required',
                'description' => 'nullable',
                'type' => ['required', Rule::in([FreeGiftRule::TYPE_MIN_PURCHASE, FreeGiftRule::TYPE_BUY_GET])],
                'is_active' => 'required|in:0,1',
                'is_multiple' => 'required|in:0,1',
            ];

            if ($isBuyGet) {
                $rules += [
                    'buy_qty' => 'required|integer|min:1',
                    'get_qty' => 'required|integer|min:1',
                    'products' => 'nullable|array',
                    'products.*' => ['string', 'regex:/^(ticket|package):\d+$/'],
                ];
            } else {
                $rules += [
                    'min_purchase' => 'required|numeric',
                    'wahana_id' => 'required|array',
                    'wahana_id.*' => 'required|exists:wahanas,id',
                    'qty' => 'required|array',
                    'qty.*' => 'required|numeric|min:1',
                ];
            }

            $rules += FreeGiftRule::scheduleRules();

            // Validasi
            $data = $request->validate($rules);

            $dataRule = collect($data)->except(array_merge(['wahana_id', 'qty', 'products'], FreeGiftRule::SCHEDULE_FIELDS))->toArray()
                + FreeGiftRule::scheduleAttributes($data);
            if ($isBuyGet) {
                $dataRule['min_purchase'] = 0;
            } else {
                $dataRule['buy_qty'] = 1;
                $dataRule['get_qty'] = 1;
            }

            if ($id !== null) {
                // Update
                $FreeGiftRule = FreeGiftRule::findOrFail($id);
                $FreeGiftRule->update($dataRule);

                // Hapus wahana & produk sebelumnya
                FreeGiftRuleWahana::where('free_gift_rule_id', $FreeGiftRule->id)->delete();
                FreeGiftRuleItem::where('free_gift_rule_id', $FreeGiftRule->id)->delete();

                $msg = 'Free Gift Rule updated successfully';
            } else {
                // Create
                $FreeGiftRule = FreeGiftRule::create($dataRule);
                $msg = 'Free Gift Rule saved successfully';
            }

            if ($isBuyGet) {
                // Produk yang ikut promo (kosong = semua produk)
                foreach (array_unique($data['products'] ?? []) as $product) {
                    [$type, $productId] = explode(':', $product);
                    $exists = $type === 'ticket' ? Ticket::whereKey($productId)->exists() : TicketPackage::whereKey($productId)->exists();
                    if (!$exists) {
                        continue;
                    }
                    FreeGiftRuleItem::create([
                        'free_gift_rule_id' => $FreeGiftRule->id,
                        'ticket_id' => $type === 'ticket' ? $productId : null,
                        'ticket_package_id' => $type === 'package' ? $productId : null,
                    ]);
                }
            } else {
                // Simpan wahana baru
                for ($i = 0; $i < count($data['wahana_id']); $i++) {
                    FreeGiftRuleWahana::create([
                        'free_gift_rule_id' => $FreeGiftRule->id,
                        'wahana_id' => $data['wahana_id'][$i],
                        'qty' => $data['qty'][$i],
                    ]);
                }
            }

            DB::commit();
            return redirect()->route('promo')->with('success', $msg);
        } catch (ValidationException $e) {
            DB::rollback();
            return back()->withErrors($e->validator)->withInput();
        } catch (\Exception $e) {
            DB::rollback();
            return back()->with('error', $e->getMessage())->withInput();
        }
    }


    public function destroy(Request $request)
    {
        try {
            $rule = FreeGiftRule::findOrFail($request->input('id'));
            if ($rule->usedTransactionCount() > 0) {
                return back()->with('error', 'Free gift sudah dipakai transaksi dan tidak bisa dihapus agar laporan tetap utuh. Nonaktifkan saja.');
            }
            $rule->delete();
            return back()->with('success', 'Free Gift Rule deleted successfully');
        } catch (\Exception $e) {

            return back()->with('error', $e->getMessage());
        }
    }
}
