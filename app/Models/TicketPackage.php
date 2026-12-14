<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasPromoSchedule;

class TicketPackage extends Model
{
    use HasFactory, HasPromoSchedule;
    protected $fillable = ['name', 'description', 'price', 'quota', 'is_active', 'start_date', 'end_date', 'days', 'start_time', 'end_time'];

    /**
     * Jumlah transaksi yang memakai paket ini. Paket yang sudah dipakai tidak boleh
     * dihapus (laporan akan kehilangan nama paket) — cukup dinonaktifkan.
     */
    public function usedTransactionCount(): int
    {
        return TransactionDetail::where('ticket_package_id', $this->id)->distinct()->count('transaction_id')
            + TransactionFreeGift::where('ticket_package_id', $this->id)->distinct()->count('transaction_id');
    }

    public function wahanas()
    {
        return $this->belongsToMany(Wahana::class, 'ticket_package_wahanas')->withPivot('qty');
    }
}
