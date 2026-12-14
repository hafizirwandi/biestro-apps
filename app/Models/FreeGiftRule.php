<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasPromoSchedule;

class FreeGiftRule extends Model
{
    use HasFactory, HasPromoSchedule;

    public const TYPE_MIN_PURCHASE = 'min_purchase';
    public const TYPE_BUY_GET = 'buy_get';

    protected $fillable = ['name', 'type', 'min_purchase', 'buy_qty', 'get_qty', 'is_multiple', 'is_active', 'description', 'start_date', 'end_date', 'days', 'start_time', 'end_time'];

    public function wahanas()
    {
        return $this->belongsToMany(Wahana::class, 'free_gift_rule_wahanas')->withPivot('qty');
    }

    /** Produk yang ikut promo beli X gratis Y (kosong = semua produk). */
    public function items()
    {
        return $this->hasMany(FreeGiftRuleItem::class);
    }

    /**
     * Jumlah transaksi yang memakai rule ini. Rule yang sudah dipakai tidak boleh
     * dihapus: issued_tickets.free_gift_rule_id akan jadi NULL sehingga tiket
     * gratis terhitung sebagai "Sold" di laporan — cukup dinonaktifkan.
     */
    public function usedTransactionCount(): int
    {
        return TransactionFreeGift::where('free_gift_rule_id', $this->id)->distinct()->count('transaction_id');
    }

    public function isBuyGet(): bool
    {
        return $this->type === self::TYPE_BUY_GET;
    }
}
