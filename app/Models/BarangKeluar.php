<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'no_faktur',
    'tanggal_keluar',
    'pelanggan_id',
    'user_id',
    'total_item',
    'total_modal',
    'total_harga',
    'total_laba',
    'metode_bayar',
    'uang_bayar',
    'kembalian',
    'keterangan',
])]
class BarangKeluar extends Model
{
    protected $table = 'barang_keluar';

    protected function casts(): array
    {
        return [
            'tanggal_keluar' => 'date:Y-m-d',
            'total_item' => 'integer',
            'total_modal' => 'integer',
            'total_harga' => 'integer',
            'total_laba' => 'integer',
            'uang_bayar' => 'integer',
            'kembalian' => 'integer',
        ];
    }

    public function pelanggan(): BelongsTo
    {
        return $this->belongsTo(Pelanggan::class, 'pelanggan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(DetailBarangKeluar::class, 'barang_keluar_id');
    }
}
