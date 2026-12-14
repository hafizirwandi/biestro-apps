<?php

namespace App\Services;

use App\Models\FreeGiftRule;
use App\Models\Ticket;
use App\Models\TicketPackage;

/**
 * Menghitung free gift dari isi keranjang.
 *
 * - min_purchase : total belanja >= min_purchase → dapat wahana gratis sesuai rule.
 * - buy_get      : beli X produk → gratis Y produk yang SAMA (mis. beli 1 gratis 1).
 */
class FreeGiftCalculator
{
    /**
     * @param array $orderList [{id, type: ticket|package, price, qty}, ...]
     */
    public function calculate(array $orderList): array
    {
        $totalHarga = 0;
        foreach ($orderList as $item) {
            $totalHarga += (float) ($item['price'] ?? 0) * (int) ($item['qty'] ?? 0);
        }

        $rules = FreeGiftRule::with(['wahanas', 'items'])
            ->where('is_active', 1)
            ->get()
            ->filter(fn(FreeGiftRule $rule) => $rule->isAvailableAt());

        $result = [];
        $wahanaFree = [];

        foreach ($rules as $rule) {
            if ($rule->isBuyGet()) {
                foreach ($this->buyGetGifts($rule, $orderList) as $gift) {
                    $result[] = $gift;
                }
                continue;
            }

            $minPurchase = (float) $rule->min_purchase;
            if ($minPurchase <= 0 || $totalHarga < $minPurchase) {
                continue;
            }

            $multiplier = $rule->is_multiple ? (int) floor($totalHarga / $minPurchase) : 1;
            $gifts = [];

            foreach ($rule->wahanas as $wahana) {
                $gifts[] = [
                    'wahana_id' => $wahana->id,
                    'wahana' => $wahana->name,
                    'qty' => $wahana->pivot->qty,
                ];

                $wahanaFree[$wahana->id] ??= ['wahana_id' => $wahana->id, 'wahana' => $wahana->name, 'qty' => 0];
                $wahanaFree[$wahana->id]['qty'] += (int) ($wahana->pivot->qty * $multiplier);
            }

            $result[] = [
                'type' => FreeGiftRule::TYPE_MIN_PURCHASE,
                'rule_id' => $rule->id,
                'rule_name' => $rule->name,
                'multiple' => $multiplier,
                'gifts' => $gifts,
            ];
        }

        return [
            'total_harga' => $totalHarga,
            'free_gifts' => $result,
            'wahana_free' => array_values($wahanaFree),
        ];
    }

    /**
     * Satu entry per produk di keranjang yang memenuhi rule beli X gratis Y.
     * 'multiple' = jumlah produk gratis.
     */
    private function buyGetGifts(FreeGiftRule $rule, array $orderList): array
    {
        $buyQty = max(1, (int) $rule->buy_qty);
        $getQty = max(1, (int) $rule->get_qty);

        $eligibleTickets = $rule->items->pluck('ticket_id')->filter()->map(fn($id) => (int) $id)->all();
        $eligiblePackages = $rule->items->pluck('ticket_package_id')->filter()->map(fn($id) => (int) $id)->all();
        $appliesToAll = empty($eligibleTickets) && empty($eligiblePackages);

        // Gabungkan qty per produk (jaga-jaga produk yang sama muncul >1 baris)
        $qtyPerProduct = [];
        foreach ($orderList as $item) {
            $type = ($item['type'] ?? '') === 'package' ? 'package' : 'ticket';
            $id = (int) ($item['id'] ?? 0);
            $qty = (int) ($item['qty'] ?? 0);
            if ($id <= 0 || $qty <= 0) {
                continue;
            }

            $eligible = $appliesToAll
                || ($type === 'ticket' && in_array($id, $eligibleTickets, true))
                || ($type === 'package' && in_array($id, $eligiblePackages, true));

            if ($eligible) {
                $key = $type . ':' . $id;
                $qtyPerProduct[$key] = ($qtyPerProduct[$key] ?? 0) + $qty;
            }
        }

        $gifts = [];
        foreach ($qtyPerProduct as $key => $qty) {
            [$type, $id] = explode(':', $key);
            $sets = intdiv($qty, $buyQty);
            if (!$rule->is_multiple) {
                $sets = min($sets, 1);
            }
            $freeQty = $sets * $getQty;
            if ($freeQty <= 0) {
                continue;
            }

            $product = $type === 'package' ? TicketPackage::find($id) : Ticket::find($id);
            if (!$product) {
                continue;
            }

            $gifts[] = [
                'type' => FreeGiftRule::TYPE_BUY_GET,
                'rule_id' => $rule->id,
                'rule_name' => $rule->name,
                'multiple' => $freeQty,
                'item_type' => $type,
                'item_id' => (int) $id,
                'gifts' => [[
                    'wahana_id' => null,
                    'wahana' => $product->name,
                    'qty' => $freeQty,
                ]],
            ];
        }

        return $gifts;
    }
}
