<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Komputer yang memegang shift. Aman untuk DB prod: hanya menambah kolom nullable.
 * Shift lama bernilai NULL = diklaim komputer pertama yang membuka halaman kasir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('cashier_shifts', 'device_id')) {
            Schema::table('cashier_shifts', function (Blueprint $table) {
                $table->string('device_id', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropColumn('device_id');
        });
    }
};
