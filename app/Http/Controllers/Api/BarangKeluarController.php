<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BarangKeluar;
use App\Models\DetailBarangKeluar;
use App\Models\Pelanggan;
use App\Models\Produk;
use App\Models\StokProduk;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BarangKeluarController extends Controller
{
    /**
     * Membuat saran nomor faktur penjualan otomatis berurutan per kasir per hari.
     * Format: BKYYYYMMDDK01-0001
     */
    private function generateNoFaktur(int $userId): string
    {
        $kasirCode = 'K' . str_pad((string) $userId, 2, '0', STR_PAD_LEFT);
        $prefix = 'BK' . now()->format('Ymd') . $kasirCode . '-';

        $lastNoFaktur = BarangKeluar::where('no_faktur', 'like', $prefix . '%')
            ->orderByDesc('no_faktur')
            ->value('no_faktur');

        $nextSequence = 1;
        if ($lastNoFaktur) {
            $lastNumber = (int) substr($lastNoFaktur, strlen($prefix));
            $nextSequence = $lastNumber + 1;
        }

        return $prefix . str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
    }

    // 1. Referensi Form Kasir: No. Faktur Otomatis (per ID Kasir), Pelanggan, & Produk + Stok
    public function referensi(Request $request)
    {
        $pelanggan = Pelanggan::orderBy('nama_pelanggan')
            ->get(['id', 'kode_pelanggan', 'nama_pelanggan', 'no_hp']);

        $produk = Produk::with([
            'satuan:id,nama_satuan',
            'kategori:id,nama_kategori',
            'stokProduk:id,produk_id,stok_sekarang,stok_minimum',
        ])
            ->orderBy('nama_produk')
            ->get([
                'id',
                'kode_produk',
                'nama_produk',
                'kategori_id',
                'satuan_id',
                'harga_beli',
                'harga_jual',
                'gambar_produk',
            ]);

        return response()->json([
            'success' => true,
            'tanggal_hari_ini' => now()->format('Y-m-d'),
            'no_faktur_otomatis' => $this->generateNoFaktur((int) $request->user()->id),
            'pelanggan' => $pelanggan,
            'produk' => $produk,
        ], 200);
    }

    // 2. Pencarian Cepat Produk Berdasarkan Kode / Barcode (Case-Insensitive)
    public function cariBarcode(string $kode)
    {
        $normalized = mb_strtolower(trim($kode));

        $produk = Produk::with([
            'satuan:id,nama_satuan',
            'kategori:id,nama_kategori',
            'stokProduk:id,produk_id,stok_sekarang,stok_minimum',
        ])
            ->whereRaw('LOWER(kode_produk) = ?', [$normalized])
            ->first([
                'id',
                'kode_produk',
                'nama_produk',
                'kategori_id',
                'satuan_id',
                'harga_beli',
                'harga_jual',
                'gambar_produk',
            ]);

        if (!$produk) {
            return response()->json([
                'success' => false,
                'message' => "Produk dengan kode / barcode \"{$kode}\" tidak ditemukan.",
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $produk,
        ], 200);
    }

    // 3. Riwayat Barang Keluar + Search + Server-Side Pagination + Ringkasan Omzet & Laba
    public function index(Request $request)
    {
        $query = BarangKeluar::with([
            'pelanggan:id,kode_pelanggan,nama_pelanggan',
            'user:id,name',
        ])
            ->withCount('details')
            ->latest('tanggal_keluar')
            ->latest('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('no_faktur', 'like', "%{$search}%")
                    ->orWhere('keterangan', 'like', "%{$search}%")
                    ->orWhere('metode_bayar', 'like', "%{$search}%")
                    ->orWhereHas('pelanggan', function ($pq) use ($search) {
                        $pq->where('nama_pelanggan', 'like', "%{$search}%")
                            ->orWhere('kode_pelanggan', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = max(1, min((int) $request->query('per_page', 15), 50));
        $paginator = $query->paginate($perPage);

        $totalTransaksi = BarangKeluar::count();
        $totalOmzet = (int) BarangKeluar::sum('total_harga');
        $totalModal = (int) BarangKeluar::sum('total_modal');
        $totalLaba = (int) BarangKeluar::sum('total_laba');
        $transaksiHariIni = BarangKeluar::whereDate('tanggal_keluar', now()->toDateString())->count();

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
            'ringkasan' => [
                'total_transaksi' => $totalTransaksi,
                'total_omzet' => $totalOmzet,
                'total_modal' => $totalModal,
                'total_laba' => $totalLaba,
                'transaksi_hari_ini' => $transaksiHariIni,
            ],
        ], 200);
    }

    // 4. Simpan Transaksi Barang Keluar Baru (Multi-Item + Kurangi Stok + Hitung Laba)
    public function store(Request $request)
    {
        $validated = $request->validate([
            'no_faktur' => 'nullable|string|max:50|unique:barang_keluar,no_faktur',
            'tanggal_keluar' => 'required|date_format:Y-m-d',
            'pelanggan_id' => 'nullable|integer|exists:pelanggan,id',
            'metode_bayar' => 'required|in:tunai,qris,transfer',
            'uang_bayar' => 'required|integer|min:0',
            'keterangan' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.produk_id' => 'required|integer|distinct|exists:produk,id',
            'items.*.jumlah' => 'required|integer|min:1',
            'items.*.harga_jual' => 'nullable|integer|min:0',
        ], [
            'no_faktur.unique' => 'Nomor faktur ini sudah tercatat sebelumnya.',
            'tanggal_keluar.required' => 'Tanggal barang keluar wajib diisi.',
            'tanggal_keluar.date_format' => 'Format tanggal harus YYYY-MM-DD.',
            'pelanggan_id.exists' => 'Data pelanggan tidak ditemukan.',
            'metode_bayar.required' => 'Metode pembayaran wajib dipilih.',
            'metode_bayar.in' => 'Metode pembayaran harus tunai, qris, atau transfer.',
            'uang_bayar.required' => 'Nominal uang bayar wajib diisi.',
            'uang_bayar.min' => 'Nominal uang bayar tidak boleh negatif.',
            'items.required' => 'Minimal harus ada 1 item barang keluar.',
            'items.min' => 'Minimal harus ada 1 item barang keluar.',
            'items.*.produk_id.required' => 'Produk pada rincian item wajib dipilih.',
            'items.*.produk_id.distinct' => 'Terdapat produk yang dipilih lebih dari satu kali dalam satu transaksi.',
            'items.*.produk_id.exists' => 'Salah satu produk tidak ditemukan.',
            'items.*.jumlah.required' => 'Jumlah barang keluar wajib diisi.',
            'items.*.jumlah.min' => 'Jumlah barang keluar minimal 1.',
            'items.*.harga_jual.min' => 'Harga jual tidak boleh bernilai negatif.',
        ]);

        try {
            $transaksi = DB::transaction(function () use ($validated, $request) {
                // Urutkan item by produk_id untuk menghindari deadlock saat lock baris
                $items = collect($validated['items'])
                    ->sortBy(fn ($item) => (int) $item['produk_id'])
                    ->values()
                    ->all();

                $totalItem = 0;
                $totalModal = 0;
                $totalHarga = 0;
                $totalLaba = 0;
                $preparedDetails = [];

                foreach ($items as $item) {
                    $produkId = (int) $item['produk_id'];
                    $jumlah = (int) $item['jumlah'];

                    $produk = Produk::whereKey($produkId)->lockForUpdate()->firstOrFail();
                    $stok = StokProduk::where('produk_id', $produkId)->lockForUpdate()->first();

                    $stokSaatIni = $stok ? (int) $stok->stok_sekarang : 0;
                    if (!$stok || $stokSaatIni < $jumlah) {
                        throw new RuntimeException(
                            "Stok produk \"{$produk->nama_produk}\" tidak mencukupi (tersisa {$stokSaatIni}, diminta {$jumlah})."
                        );
                    }

                    $hargaModal = (int) $produk->harga_beli;
                    $hargaJual = array_key_exists('harga_jual', $item) && $item['harga_jual'] !== null
                        ? (int) $item['harga_jual']
                        : (int) $produk->harga_jual;

                    $subtotalModal = $jumlah * $hargaModal;
                    $subtotalJual = $jumlah * $hargaJual;
                    $laba = $subtotalJual - $subtotalModal;

                    $totalItem += $jumlah;
                    $totalModal += $subtotalModal;
                    $totalHarga += $subtotalJual;
                    $totalLaba += $laba;

                    $preparedDetails[] = [
                        'produk_id' => $produkId,
                        'jumlah' => $jumlah,
                        'harga_modal' => $hargaModal,
                        'harga_jual' => $hargaJual,
                        'subtotal_modal' => $subtotalModal,
                        'subtotal_jual' => $subtotalJual,
                        'laba' => $laba,
                        'stok_model' => $stok,
                    ];
                }

                $metodeBayar = $validated['metode_bayar'];
                $uangBayar = (int) $validated['uang_bayar'];

                if ($metodeBayar === 'tunai') {
                    if ($uangBayar < $totalHarga) {
                        throw new RuntimeException(
                            'Uang bayar tunai (Rp ' . number_format($uangBayar, 0, ',', '.') .
                            ') kurang dari total belanja (Rp ' . number_format($totalHarga, 0, ',', '.') . ').'
                        );
                    }
                    $kembalian = $uangBayar - $totalHarga;
                } else {
                    $uangBayar = $totalHarga;
                    $kembalian = 0;
                }

                // 1. Tentukan No. Faktur (auto-generate per ID Kasir jika kosong) & Simpan Header
                $noFaktur = filled($validated['no_faktur'] ?? null)
                    ? strtoupper(trim($validated['no_faktur']))
                    : $this->generateNoFaktur((int) $request->user()->id);

                $barangKeluar = BarangKeluar::create([
                    'no_faktur' => $noFaktur,
                    'tanggal_keluar' => $validated['tanggal_keluar'],
                    'pelanggan_id' => filled($validated['pelanggan_id'] ?? null)
                        ? (int) $validated['pelanggan_id']
                        : null,
                    'user_id' => $request->user()->id,
                    'total_item' => $totalItem,
                    'total_modal' => $totalModal,
                    'total_harga' => $totalHarga,
                    'total_laba' => $totalLaba,
                    'metode_bayar' => $metodeBayar,
                    'uang_bayar' => $uangBayar,
                    'kembalian' => $kembalian,
                    'keterangan' => filled($validated['keterangan'] ?? null)
                        ? trim($validated['keterangan'])
                        : null,
                ]);

                // 2. Simpan Detail & Kurangi Stok
                foreach ($preparedDetails as $detail) {
                    $stokModel = $detail['stok_model'];
                    unset($detail['stok_model']);

                    DetailBarangKeluar::create([
                        'barang_keluar_id' => $barangKeluar->id,
                        ...$detail,
                    ]);

                    $stokModel->decrement('stok_sekarang', $detail['jumlah']);
                }

                return $barangKeluar->load([
                    'pelanggan:id,kode_pelanggan,nama_pelanggan,no_hp',
                    'user:id,name',
                    'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli,harga_jual,gambar_produk',
                    'details.produk.satuan:id,nama_satuan',
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Transaksi barang keluar berhasil disimpan dan stok telah dikurangi.',
                'data' => $transaksi,
            ], 201);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal menyimpan transaksi barang keluar.',
            ], 422);
        }
    }

    // 5. Detail Lengkap 1 Struk / Faktur Barang Keluar
    public function show(BarangKeluar $barangKeluar)
    {
        $barangKeluar->load([
            'pelanggan:id,kode_pelanggan,nama_pelanggan,no_hp,alamat',
            'user:id,name',
            'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli,harga_jual,gambar_produk',
            'details.produk.satuan:id,nama_satuan',
            'details.produk.stokProduk:id,produk_id,stok_sekarang,stok_minimum',
        ]);

        return response()->json([
            'success' => true,
            'data' => $barangKeluar,
        ], 200);
    }

    // 6. Edit Transaksi Tersimpan (Restore-Then-Deduct dalam 1 DB::transaction)
    public function update(Request $request, BarangKeluar $barangKeluar)
    {
        $validated = $request->validate([
            'tanggal_keluar' => 'required|date_format:Y-m-d',
            'pelanggan_id' => 'nullable|integer|exists:pelanggan,id',
            'metode_bayar' => 'required|in:tunai,qris,transfer',
            'uang_bayar' => 'required|integer|min:0',
            'keterangan' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.produk_id' => 'required|integer|distinct|exists:produk,id',
            'items.*.jumlah' => 'required|integer|min:1',
            'items.*.harga_jual' => 'nullable|integer|min:0',
        ], [
            'tanggal_keluar.required' => 'Tanggal barang keluar wajib diisi.',
            'tanggal_keluar.date_format' => 'Format tanggal harus YYYY-MM-DD.',
            'pelanggan_id.exists' => 'Data pelanggan tidak ditemukan.',
            'metode_bayar.required' => 'Metode pembayaran wajib dipilih.',
            'metode_bayar.in' => 'Metode pembayaran harus tunai, qris, atau transfer.',
            'uang_bayar.required' => 'Nominal uang bayar wajib diisi.',
            'uang_bayar.min' => 'Nominal uang bayar tidak boleh negatif.',
            'items.required' => 'Minimal harus ada 1 item barang keluar.',
            'items.min' => 'Minimal harus ada 1 item barang keluar.',
            'items.*.produk_id.required' => 'Produk pada rincian item wajib dipilih.',
            'items.*.produk_id.distinct' => 'Terdapat produk yang dipilih lebih dari satu kali dalam satu transaksi.',
            'items.*.produk_id.exists' => 'Salah satu produk tidak ditemukan.',
            'items.*.jumlah.required' => 'Jumlah barang keluar wajib diisi.',
            'items.*.jumlah.min' => 'Jumlah barang keluar minimal 1.',
            'items.*.harga_jual.min' => 'Harga jual tidak boleh bernilai negatif.',
        ]);

        try {
            $updated = DB::transaction(function () use ($validated, $barangKeluar) {
                // 1. Kunci header transaksi agar tidak diedit bersamaan oleh kasir lain
                $header = BarangKeluar::whereKey($barangKeluar->id)->lockForUpdate()->firstOrFail();

                // 2. Ambil seluruh detail lama & simpan harga_modal historis per produk
                $oldDetails = $header->details()->orderBy('produk_id')->get();
                $historicalModalMap = [];
                foreach ($oldDetails as $old) {
                    $historicalModalMap[(int) $old->produk_id] = (int) $old->harga_modal;
                }

                $newItems = collect($validated['items'])
                    ->sortBy(fn ($item) => (int) $item['produk_id'])
                    ->values()
                    ->all();

                // 3. Kunci seluruh Produk & StokProduk terlibat secara terurut (anti-deadlock)
                $allProdukIds = collect($oldDetails->pluck('produk_id'))
                    ->merge(collect($newItems)->pluck('produk_id'))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->sort()
                    ->values();

                $produkMap = [];
                $stokMap = [];
                foreach ($allProdukIds as $pid) {
                    $produkMap[$pid] = Produk::whereKey($pid)->lockForUpdate()->firstOrFail();
                    $stokMap[$pid] = StokProduk::where('produk_id', $pid)->lockForUpdate()->first();
                }

                // 4. Restore stok seluruh item lama
                foreach ($oldDetails as $old) {
                    $pid = (int) $old->produk_id;
                    if (!empty($stokMap[$pid])) {
                        $stokMap[$pid]->increment('stok_sekarang', (int) $old->jumlah);
                    }
                }

                // 5. Hapus seluruh detail lama
                $header->details()->delete();

                // 6. Validasi stok & kurangi sesuai item baru
                $totalItem = 0;
                $totalModal = 0;
                $totalHarga = 0;
                $totalLaba = 0;
                $preparedDetails = [];

                foreach ($newItems as $item) {
                    $produkId = (int) $item['produk_id'];
                    $jumlah = (int) $item['jumlah'];

                    $produk = $produkMap[$produkId];
                    $stok = $stokMap[$produkId] ?? null;

                    $stokTersedia = $stok ? (int) $stok->fresh()->stok_sekarang : 0;
                    if (!$stok || $stokTersedia < $jumlah) {
                        throw new RuntimeException(
                            "Edit ditolak! Stok produk \"{$produk->nama_produk}\" tidak mencukupi (tersedia {$stokTersedia}, diminta {$jumlah})."
                        );
                    }

                    // Pertahankan harga_modal historis jika produk sudah ada di faktur lama;
                    // produk baru yang ditambahkan mengambil harga_beli master terbaru.
                    $hargaModal = array_key_exists($produkId, $historicalModalMap)
                        ? $historicalModalMap[$produkId]
                        : (int) $produk->harga_beli;

                    $hargaJual = array_key_exists('harga_jual', $item) && $item['harga_jual'] !== null
                        ? (int) $item['harga_jual']
                        : (int) $produk->harga_jual;

                    $subtotalModal = $jumlah * $hargaModal;
                    $subtotalJual = $jumlah * $hargaJual;
                    $laba = $subtotalJual - $subtotalModal;

                    $totalItem += $jumlah;
                    $totalModal += $subtotalModal;
                    $totalHarga += $subtotalJual;
                    $totalLaba += $laba;

                    $preparedDetails[] = [
                        'produk_id' => $produkId,
                        'jumlah' => $jumlah,
                        'harga_modal' => $hargaModal,
                        'harga_jual' => $hargaJual,
                        'subtotal_modal' => $subtotalModal,
                        'subtotal_jual' => $subtotalJual,
                        'laba' => $laba,
                    ];

                    $stok->decrement('stok_sekarang', $jumlah);
                }

                // 7. Validasi pembayaran
                $metodeBayar = $validated['metode_bayar'];
                $uangBayar = (int) $validated['uang_bayar'];

                if ($metodeBayar === 'tunai') {
                    if ($uangBayar < $totalHarga) {
                        throw new RuntimeException(
                            'Uang bayar tunai (Rp ' . number_format($uangBayar, 0, ',', '.') .
                            ') kurang dari total belanja terbaru (Rp ' . number_format($totalHarga, 0, ',', '.') . ').'
                        );
                    }
                    $kembalian = $uangBayar - $totalHarga;
                } else {
                    $uangBayar = $totalHarga;
                    $kembalian = 0;
                }

                // 8. Perbarui header (no_faktur tetap terkunci / immutable) & simpan detail baru
                $header->update([
                    'tanggal_keluar' => $validated['tanggal_keluar'],
                    'pelanggan_id' => filled($validated['pelanggan_id'] ?? null)
                        ? (int) $validated['pelanggan_id']
                        : null,
                    'total_item' => $totalItem,
                    'total_modal' => $totalModal,
                    'total_harga' => $totalHarga,
                    'total_laba' => $totalLaba,
                    'metode_bayar' => $metodeBayar,
                    'uang_bayar' => $uangBayar,
                    'kembalian' => $kembalian,
                    'keterangan' => filled($validated['keterangan'] ?? null)
                        ? trim($validated['keterangan'])
                        : null,
                ]);

                foreach ($preparedDetails as $detail) {
                    DetailBarangKeluar::create([
                        'barang_keluar_id' => $header->id,
                        ...$detail,
                    ]);
                }

                return $header->fresh()->load([
                    'pelanggan:id,kode_pelanggan,nama_pelanggan,no_hp',
                    'user:id,name',
                    'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli,harga_jual,gambar_produk',
                    'details.produk.satuan:id,nama_satuan',
                    'details.produk.stokProduk:id,produk_id,stok_sekarang,stok_minimum',
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Transaksi barang keluar berhasil diperbarui dan stok telah disesuaikan.',
                'data' => $updated,
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal memperbarui transaksi barang keluar.',
            ], 422);
        }
    }

    // 7. Hapus / Batalkan Transaksi + Kembalikan Seluruh Stok (Anti Double-Restock)
    public function destroy(BarangKeluar $barangKeluar)
    {
        try {
            $deleted = DB::transaction(function () use ($barangKeluar) {
                $header = BarangKeluar::whereKey($barangKeluar->id)->lockForUpdate()->first();
                if (!$header) {
                    return false;
                }

                $details = $header->details()->orderBy('produk_id')->get();
                foreach ($details as $detail) {
                    $stok = StokProduk::where('produk_id', $detail->produk_id)
                        ->lockForUpdate()
                        ->first();
                    if ($stok) {
                        $stok->increment('stok_sekarang', (int) $detail->jumlah);
                    }
                }

                $header->delete();
                return true;
            });

            if (!$deleted) {
                return response()->json([
                    'success' => false,
                    'message' => 'Transaksi sudah dibatalkan sebelumnya.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Transaksi barang keluar berhasil dibatalkan dan seluruh stok telah dikembalikan.',
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal menghapus transaksi barang keluar.',
            ], 422);
        }
    }
}
