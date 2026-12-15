<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProdukController;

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

    Route::post('/logout', [AuthController::class, 'logout']);
});
