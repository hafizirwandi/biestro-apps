<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FreeGiftRuleItem extends Model
{
    protected $fillable = ['free_gift_rule_id', 'ticket_id', 'ticket_package_id'];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function ticketPackage()
    {
        return $this->belongsTo(TicketPackage::class);
    }
}
