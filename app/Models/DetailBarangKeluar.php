<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'barang_keluar_id',
    'produk_id',
    'jumlah',
    'harga_modal',
    'harga_jual',
    'subtotal_modal',
    'subtotal_jual',
    'laba',
])]
class DetailBarangKeluar extends Model
{
    protected $table = 'detail_barang_keluar';

    protected function casts(): array
    {
        return [
            'jumlah' => 'integer',
            'harga_modal' => 'integer',
            'harga_jual' => 'integer',
            'subtotal_modal' => 'integer',
            'subtotal_jual' => 'integer',
            'laba' => 'integer',
        ];
    }

    public function barangKeluar(): BelongsTo
    {
        return $this->belongsTo(BarangKeluar::class, 'barang_keluar_id');
    }

    public function produk(): BelongsTo
    {
        return $this->belongsTo(Produk::class, 'produk_id');
    }
}
