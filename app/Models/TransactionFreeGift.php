<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionFreeGift extends Model
{
    use HasFactory;
    protected $fillable = [
        'transaction_id',
        'free_gift_rule_id',
        'ticket_id',
        'ticket_package_id',
        'quantity',
        'is_claim',
        'claimed_at'
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }


    public function freeGiftRule()
    {
        return $this->belongsTo(FreeGiftRule::class);
    }
    /** Produk gratis untuk rule beli X gratis Y. */
    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function ticketPackage()
    {
        return $this->belongsTo(TicketPackage::class);
    }

    public function issuedTickets()
    {
        return $this->hasMany(IssuedTicket::class);
    }
}
