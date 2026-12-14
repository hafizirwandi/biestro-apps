<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Promo: jadwal berlaku untuk Paket Tiket & Free Gift.
 *
 * Aman untuk DB prod: hanya MENAMBAH kolom nullable. Data lama bernilai NULL
 * = berlaku setiap hari tanpa batas tanggal/jam (perilaku sama seperti sebelumnya).
 * Tidak ada kolom yang dipakai laporan yang diubah.
 */
return new class extends Migration
{
    private array $tables = ['ticket_packages', 'free_gift_rules'];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'start_date')) {
                    $table->date('start_date')->nullable();
                }
                if (!Schema::hasColumn($tableName, 'end_date')) {
                    $table->date('end_date')->nullable();
                }
                // Hari berlaku, ISO: 1 = Senin ... 7 = Minggu. NULL = setiap hari.
                if (!Schema::hasColumn($tableName, 'days')) {
                    $table->string('days', 20)->nullable();
                }
                if (!Schema::hasColumn($tableName, 'start_time')) {
                    $table->time('start_time')->nullable();
                }
                if (!Schema::hasColumn($tableName, 'end_time')) {
                    $table->time('end_time')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['start_date', 'end_date', 'days', 'start_time', 'end_time']);
            });
        }
    }
};
