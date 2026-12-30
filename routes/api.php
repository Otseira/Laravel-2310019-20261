<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BarangKeluarController;
use App\Http\Controllers\Api\BarangMasukController;
use App\Http\Controllers\Api\PelangganController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProdukController;
use App\Http\Controllers\Api\SupplierController;

use Illuminate\Support\Facades\Route;
// Endpoint Publik (Belum punya token)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
// Endpoint Terproteksi (Wajib membawa Header Authorization: Bearer <token>)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::put('/profile', [ProfileController::class, 'updateProfile']);
    Route::put('/profile/password', [ProfileController::class, 'updatePassword']);
    Route::post('/profile/photo', [ProfileController::class, 'updatePhoto']);

    // Referensi & Quick-Add Kategori / Satuan
    Route::get('/produk/referensi', [ProdukController::class, 'referensi']);
    Route::post('/kategori', [ProdukController::class, 'storeKategori']);
    Route::post('/satuan', [ProdukController::class, 'storeSatuan']);
    // CRUD Master Produk + Stok Terpisah
    Route::get('/produk', [ProdukController::class, 'index']);
    Route::post('/produk', [ProdukController::class, 'store']);
    Route::get('/produk/{produk}', [ProdukController::class, 'show']);
    Route::put('/produk/{produk}', [ProdukController::class, 'update']);
    Route::delete('/produk/{produk}', [ProdukController::class, 'destroy']);

    // CRUD Master Pelanggan
    Route::get('/pelanggan', [PelangganController::class, 'index']);
    Route::post('/pelanggan', [PelangganController::class, 'store']);
    Route::get('/pelanggan/{pelanggan}', [PelangganController::class, 'show']);
    Route::put('/pelanggan/{pelanggan}', [PelangganController::class, 'update']);
    Route::delete('/pelanggan/{pelanggan}', [PelangganController::class, 'destroy']);

    // CRUD Master Supplier
    Route::get('/supplier', [SupplierController::class, 'index']);
    Route::post('/supplier', [SupplierController::class, 'store']);
    Route::get('/supplier/{supplier}', [SupplierController::class, 'show']);
    Route::put('/supplier/{supplier}', [SupplierController::class, 'update']);
    Route::delete('/supplier/{supplier}', [SupplierController::class, 'destroy']);

    // Transaksi Barang Masuk (Header - Detail + DB Transaction)
    Route::get('/barang-masuk/referensi', [BarangMasukController::class, 'referensi']);
    Route::get('/barang-masuk', [BarangMasukController::class, 'index']);
    Route::post('/barang-masuk', [BarangMasukController::class, 'store']);
    Route::get('/barang-masuk/{barangMasuk}', [BarangMasukController::class, 'show']);
    Route::put('/barang-masuk/{barangMasuk}', [BarangMasukController::class, 'update']);
    Route::delete('/barang-masuk/{barangMasuk}', [BarangMasukController::class, 'destroy']);

    // Transaksi Barang Keluar / Kasir (Header - Detail + Edit + Laba + Barcode)
    Route::get('/barang-keluar/referensi', [BarangKeluarController::class, 'referensi']);
    Route::get('/barang-keluar/cari-barcode/{kode}', [BarangKeluarController::class, 'cariBarcode'])
        ->where('kode', '.*');
    Route::get('/barang-keluar', [BarangKeluarController::class, 'index']);
    Route::post('/barang-keluar', [BarangKeluarController::class, 'store']);
    Route::get('/barang-keluar/{barangKeluar}', [BarangKeluarController::class, 'show']);
    Route::put('/barang-keluar/{barangKeluar}', [BarangKeluarController::class, 'update']);
    Route::delete('/barang-keluar/{barangKeluar}', [BarangKeluarController::class, 'destroy']);

    Route::post('/logout', [AuthController::class, 'logout']);
});
