<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('barang_keluar', function (Blueprint $table) {
            $table->id();
            $table->string('no_faktur', 50)->unique();
            $table->date('tanggal_keluar')->index();
            $table->foreignId('pelanggan_id')->nullable()->constrained('pelanggan')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('total_item')->default(0);
            $table->unsignedBigInteger('total_modal')->default(0);
            $table->unsignedBigInteger('total_harga')->default(0);
            $table->bigInteger('total_laba')->default(0);
            $table->string('metode_bayar', 30)->default('tunai');
            $table->unsignedBigInteger('uang_bayar')->default(0);
            $table->unsignedBigInteger('kembalian')->default(0);
            $table->text('keterangan')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('barang_keluar');
    }
};
