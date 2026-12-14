<?php

namespace App\Http\Controllers;

use App\Models\FreeGiftRule;
use App\Models\TicketPackage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Modul Promo: satu tempat untuk semua program promo.
 *
 * Data tetap disimpan di tabel asal (ticket_packages & free_gift_rules) supaya
 * transaksi lama dan laporan tidak terpengaruh. Modul ini menyatukan daftar,
 * status aktif/nonaktif, dan jadwalnya.
 */
class PromoController extends Controller
{
    /** Jenis promo → label, model, permission prefix, route form. */
    public const KINDS = [
        'package' => ['label' => 'Paket Tiket', 'perm' => 'ticket-package'],
        'min_purchase' => ['label' => 'Free Gift Min. Transaksi', 'perm' => 'free-gift'],
        'buy_get' => ['label' => 'Beli X Gratis Y', 'perm' => 'free-gift'],
    ];

    public function index(Request $request)
    {
        abort_unless(Gate::any(['ticket-package-list', 'free-gift-list']), 403);

        $rows = $this->rows();

        $counts = [
            'all' => $rows->count(),
            'running' => $rows->where('status', 'running')->count(),
        ];
        foreach (array_keys(self::KINDS) as $kind) {
            $counts[$kind] = $rows->where('kind', $kind)->count();
        }

        if ($request->filled('type') && isset(self::KINDS[$request->type])) {
            $rows = $rows->where('kind', $request->type);
        }
        if ($request->filled('status')) {
            $rows = $rows->where('status', $request->status);
        }

        return view('promo.index', [
            'rows' => $rows->values(),
            'counts' => $counts,
            'kinds' => self::KINDS,
        ]);
    }

    /** Aktif / nonaktifkan program. */
    public function toggle(Request $request)
    {
        $model = $this->findPromo($request->input('kind'), $request->input('id'), 'edit');

        $model->is_active = !$model->is_active;
        $model->save();

        return back()->with('success', '"' . $model->name . '" ' . ($model->is_active ? 'diaktifkan' : 'dinonaktifkan') . '.');
    }

    /** Hapus program — hanya jika belum pernah dipakai transaksi. */
    public function destroy(Request $request)
    {
        $model = $this->findPromo($request->input('kind'), $request->input('id'), 'delete');

        $used = $model->usedTransactionCount();
        if ($used > 0) {
            return back()->with('error', '"' . $model->name . '" sudah dipakai di ' . $used . ' transaksi dan tidak bisa dihapus agar laporan tetap utuh. Nonaktifkan saja.');
        }

        $model->delete();

        return back()->with('success', '"' . $model->name . '" berhasil dihapus.');
    }

    /** @return TicketPackage|FreeGiftRule */
    private function findPromo(?string $kind, $id, string $action)
    {
        abort_unless(isset(self::KINDS[$kind]), 404);
        abort_unless(Gate::allows(self::KINDS[$kind]['perm'] . '-' . $action), 403);

        return $kind === 'package' ? TicketPackage::findOrFail($id) : FreeGiftRule::findOrFail($id);
    }

    /** Gabungkan paket & free gift jadi satu daftar seragam. */
    private function rows(): Collection
    {
        $rows = collect();

        if (Gate::allows('ticket-package-list')) {
            foreach (TicketPackage::with('wahanas')->get() as $p) {
                $rows->push($this->row('package', $p, [
                    'benefit' => $p->wahanas->map(fn($w) => $w->name . ' (' . $w->pivot->qty . ')')->all(),
                    'condition' => format_rupiah($p->price),
                    'edit_url' => route('ticket-package.edit', $p->id),
                ]));
            }
        }

        if (Gate::allows('free-gift-list')) {
            foreach (FreeGiftRule::with(['wahanas', 'items.ticket', 'items.ticketPackage'])->get() as $r) {
                if ($r->isBuyGet()) {
                    $benefit = $r->items->map(fn($i) => $i->ticket?->name ?? $i->ticketPackage?->name)->filter()->values()->all() ?: ['Semua produk'];
                    $condition = 'Beli ' . $r->buy_qty . ' Gratis ' . $r->get_qty . ($r->is_multiple ? ' (kelipatan)' : '');
                } else {
                    $benefit = $r->wahanas->map(fn($w) => $w->name . ' (' . $w->pivot->qty . ')')->all();
                    $condition = 'Min. ' . format_rupiah($r->min_purchase) . ($r->is_multiple ? ' (kelipatan)' : '');
                }

                $rows->push($this->row($r->isBuyGet() ? 'buy_get' : 'min_purchase', $r, [
                    'benefit' => $benefit,
                    'condition' => $condition,
                    'edit_url' => route('free-gift.edit', $r->id),
                ]));
            }
        }

        // Yang sedang berjalan di atas, lalu urut nama
        $order = ['running' => 0, 'off_hours' => 1, 'scheduled' => 2, 'inactive' => 3, 'ended' => 4];
        return $rows->sortBy([fn($a, $b) => $order[$a['status']] <=> $order[$b['status']], ['name', 'asc']])->values();
    }

    private function row(string $kind, $model, array $extra): array
    {
        return array_merge([
            'kind' => $kind,
            'kind_label' => self::KINDS[$kind]['label'],
            'perm' => self::KINDS[$kind]['perm'],
            'id' => $model->id,
            'name' => $model->name,
            'description' => $model->description,
            'is_active' => (bool) $model->is_active,
            'status' => $model->is_active ? $model->scheduleStatus() : 'inactive',
            'schedule' => $model->scheduleLabel(),
        ], $extra);
    }
}
