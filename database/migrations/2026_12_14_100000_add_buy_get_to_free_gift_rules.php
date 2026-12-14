<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah tipe rule "Beli X Gratis Y" (produk yang sama) di samping
     * rule lama "Minimal Transaksi".
     */
    public function up(): void
    {
        Schema::table('free_gift_rules', function (Blueprint $table) {
            // min_purchase = rule lama (minimal transaksi), buy_get = beli X gratis Y produk yang sama
            $table->string('type', 20)->default('min_purchase')->after('description');
            $table->unsignedInteger('buy_qty')->default(1)->after('min_purchase');
            $table->unsignedInteger('get_qty')->default(1)->after('buy_qty');
        });

        // Produk yang ikut promo beli X gratis Y. Kosong = berlaku untuk semua produk.
        Schema::create('free_gift_rule_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('free_gift_rule_id')->constrained()->onDelete('cascade');
            $table->foreignId('ticket_id')->nullable()->constrained()->onDelete('cascade');
            $table->foreignId('ticket_package_id')->nullable()->constrained()->onDelete('cascade');
            $table->timestamps();
        });

        // Gratisan beli X gratis Y menunjuk ke produk yang dibeli.
        Schema::table('transaction_free_gifts', function (Blueprint $table) {
            $table->foreignId('ticket_id')->nullable()->after('free_gift_rule_id')->constrained()->onDelete('set null');
            $table->foreignId('ticket_package_id')->nullable()->after('ticket_id')->constrained()->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_free_gifts', function (Blueprint $table) {
            $table->dropForeign(['ticket_id']);
            $table->dropForeign(['ticket_package_id']);
            $table->dropColumn(['ticket_id', 'ticket_package_id']);
        });

        Schema::dropIfExists('free_gift_rule_items');

        Schema::table('free_gift_rules', function (Blueprint $table) {
            $table->dropColumn(['type', 'buy_qty', 'get_qty']);
        });
    }
};
