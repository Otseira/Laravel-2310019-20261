<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BarangMasuk;
use App\Models\DetailBarangMasuk;
use App\Models\Produk;
use App\Models\StokProduk;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BarangMasukController extends Controller
{
    /**
     * Membuat saran nomor faktur otomatis berurutan per hari.
     * Format: BM-YYYYMMDD-0001
     */
    private function generateNoFaktur(): string
    {
        $prefix = 'BM-' . now()->format('Ymd') . '-';
        $lastNoFaktur = BarangMasuk::where('no_faktur', 'like', $prefix . '%')
            ->orderByDesc('no_faktur')
            ->value('no_faktur');

        $nextSequence = 1;
        if ($lastNoFaktur) {
            $lastNumber = (int) substr($lastNoFaktur, strlen($prefix));
            $nextSequence = $lastNumber + 1;
        }
        return $prefix . str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
    }
    // 1. Referensi Form: No. Faktur Otomatis, Daftar Supplier, & Daftar Produk + Stok
    public function referensi()
    {
        $supplier = Supplier::orderBy('nama_supplier')
            ->get(['id', 'kode_supplier', 'nama_supplier', 'nama_kontak', 'no_hp']);
        $produk = Produk::with([
            'satuan:id,nama_satuan',
            'kategori:id,nama_kategori',
            'stokProduk:id,produk_id,stok_sekarang,stok_minimum'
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
                'gambar_produk'
            ]);
        return response()->json([
            'success'
            => true,
            'tanggal_hari_ini'
            => now()->format('Y-m-d'),
            'no_faktur_otomatis' => $this->generateNoFaktur(),
            'supplier'
            => $supplier,
            'produk'
            => $produk,
        ], 200);
    }
    // 2. Riwayat Transaksi Barang Masuk + Pencarian + Server-Side Pagination + Ringkasan
    public function index(Request $request)
    {
        $query = BarangMasuk::with([
            'supplier:id,kode_supplier,nama_supplier',
            'user:id,name',
        ])
            ->withCount('details')
            ->latest('tanggal_masuk')
            ->latest('id');
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('no_faktur', 'like', "%{$search}%")
                    ->orWhere('keterangan', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('nama_supplier', 'like', "%{$search}%")
                            ->orWhere('kode_supplier', 'like', "%{$search}%");
                    });
            });
        }
        $perPage = max(1, min((int) $request->query('per_page', 15), 50));
        $paginator = $query->paginate($perPage);
        $totalTransaksi = BarangMasuk::count();
        $totalNilai = (int) BarangMasuk::sum('total_harga');
        $transaksiHariIni = BarangMasuk::whereDate('tanggal_masuk', now()->toDateString())->count();
        return response()->json([
            'success'
            => true,
            'data'
            => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'
                => $paginator->lastPage(),
                'per_page'
                => $paginator->perPage(),
                'total'
                => $paginator->total(),
                'has_more'
                => $paginator->hasMorePages(),
            ],
            'ringkasan' => [
                'total_transaksi'
                => $totalTransaksi,
                'total_nilai'
                => $totalNilai,
                'transaksi_hari_ini' => $transaksiHariIni,
            ],
        ], 200);
    }
    // 3. Simpan Transaksi Barang Masuk Multi-Item + Tambah Stok + Auto-Update Harga Beli
    public function store(Request $request)
    {
        $validated = $request->validate([
            'no_faktur'
            => 'required|string|max:50|unique:barang_masuk,no_faktur',
            'tanggal_masuk'
            => 'required|date_format:Y-m-d',
            'supplier_id'
            => 'required|integer|exists:supplier,id',
            'keterangan'
            => 'nullable|string',
            'items'
            => 'required|array|min:1',
            'items.*.produk_id'
            => 'required|integer|distinct|exists:produk,id',
            'items.*.jumlah'
            => 'required|integer|min:1',
            'items.*.harga_beli'
            => 'required|integer|min:0',
        ], [
            'no_faktur.required'
            => 'Nomor faktur wajib diisi.',
            'no_faktur.unique'
            => 'Nomor faktur ini sudah tercatat sebelumnya.',
            'tanggal_masuk.required'
            => 'Tanggal barang masuk wajib diisi.',
            'tanggal_masuk.date_format'
            => 'Format tanggal harus YYYY-MM-DD.',
            'supplier_id.required'
            => 'Supplier wajib dipilih.',
            'supplier_id.exists'
            => 'Data supplier tidak ditemukan.',
            'items.required'
            => 'Minimal harus ada 1 produk barang masuk.',
            'items.min'
            => 'Minimal harus ada 1 produk barang masuk.',
            'items.*.produk_id.required' => 'Produk pada rincian item wajib dipilih.',
            'items.*.produk_id.distinct' => 'Terdapat produk yang dipilih lebih dari satu kali dalam satu faktur.',
            'items.*.produk_id.exists'
            => 'Salah satu produk tidak ditemukan.',
            'items.*.jumlah.required'
            => 'Jumlah barang masuk wajib diisi.',
            'items.*.jumlah.min'
            => 'Jumlah barang masuk minimal 1.',
            'items.*.harga_beli.required' => 'Harga beli wajib diisi.',
            'items.*.harga_beli.min'
            => 'Harga beli tidak boleh bernilai negatif.',
        ]);
        try {
            $result = DB::transaction(function () use ($validated, $request) {
                $totalItem = 0;
                $totalHarga = 0;
                $hargaDiperbarui = 0;
                $preparedDetails = [];
                // Hitung ulang subtotal & total di server agar akurat & anti-manipulasi
                foreach ($validated['items'] as $item) {
                    $jumlah = (int) $item['jumlah'];
                    $hargaBeli = (int) $item['harga_beli'];
                    $subtotal = $jumlah * $hargaBeli;
                    $totalItem += $jumlah;
                    $totalHarga += $subtotal;
                    $preparedDetails[] = [
                        'produk_id' => (int) $item['produk_id'],
                        'jumlah'
                        => $jumlah,
                        'harga_beli' => $hargaBeli,
                        'subtotal'
                        => $subtotal,
                    ];
                }
                // 1. Simpan Header Faktur
                $barangMasuk = BarangMasuk::create([
                    'no_faktur'
                    => strtoupper(trim($validated['no_faktur'])),
                    'tanggal_masuk' => $validated['tanggal_masuk'],
                    'supplier_id'
                    => (int) $validated['supplier_id'],
                    'user_id'
                    => $request->user()->id,
                    'total_item'
                    => $totalItem,
                    'total_harga'
                    => $totalHarga,
                    'keterangan'
                    => filled($validated['keterangan'] ?? null)
                        ? trim($validated['keterangan'])
                        : null,
                ]);
                // Urutkan berdasarkan produk_id untuk menghindari deadlock saat lock baris
                usort($preparedDetails, fn($a, $b) => $a['produk_id'] <=> $b['produk_id']);
                // 2. Simpan Detail, Tambah Stok (lockForUpdate), & Update Harga Beli Otomatis
                foreach ($preparedDetails as $detail) {
                    DetailBarangMasuk::create([
                        'barang_masuk_id' => $barangMasuk->id,
                        'produk_id'
                        => $detail['produk_id'],
                        'jumlah'
                        => $detail['jumlah'],
                        'harga_beli'
                        => $detail['harga_beli'],
                        'subtotal'
                        => $detail['subtotal'],
                    ]);
                    // Kunci baris master produk & perbarui harga_beli jika berbeda
                    $produk = Produk::whereKey($detail['produk_id'])
                        ->lockForUpdate()
                        ->firstOrFail();
                    if ((int) $produk->harga_beli !== $detail['harga_beli']) {
                        $produk->update(['harga_beli' => $detail['harga_beli']]);
                        $hargaDiperbarui++;
                    }
                    // Kunci baris stok produk agar aman dari race condition
                    $stok = StokProduk::where('produk_id', $produk->id)
                        ->lockForUpdate()
                        ->first();
                    if ($stok) {
                        $stok->increment('stok_sekarang', $detail['jumlah']);
                    } else {
                        StokProduk::create([
                            'produk_id'
                            => $produk->id,
                            'stok_awal'
                            => 0,
                            'stok_sekarang' => $detail['jumlah'],
                            'stok_minimum' => 5,
                        ]);
                    }
                }
                return [
                    'transaksi'
                    => $barangMasuk->load([
                        'supplier:id,kode_supplier,nama_supplier,nama_kontak,no_hp',
                        'user:id,name',
                        'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli',
                        'details.produk.satuan:id,nama_satuan',
                    ]),
                    'harga_diperbarui' => $hargaDiperbarui,
                ];
            });
            $pesan = 'Transaksi barang masuk berhasil disimpan dan stok telah ditambahkan.';
            if ($result['harga_diperbarui'] > 0) {
                $pesan .= " ({$result['harga_diperbarui']} harga beli produk otomatis diperbarui.)";
            }
            return response()->json([
                'success' => true,
                'message' => $pesan,
                'data'
                => $result['transaksi'],
            ], 201);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal menyimpan transaksi barang masuk.',
            ], 422);
        }
    }
    // 4. Detail Lengkap 1 Faktur Barang Masuk
    public function show(BarangMasuk $barangMasuk)
    {
        $barangMasuk->load([
            'supplier:id,kode_supplier,nama_supplier,nama_kontak,no_hp,alamat',
            'user:id,name',
            'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli,gambar_produk',
            'details.produk.satuan:id,nama_satuan',
        ]);
        return response()->json([
            'success' => true,
            'data'
            => $barangMasuk,
        ], 200);
    }
    // 5. Perbarui Rincian Item Barang Masuk (Header terkunci, hanya items detail yang dapat diubah)
    public function update(Request $request, BarangMasuk $barangMasuk)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.produk_id' => 'required|integer|distinct|exists:produk,id',
            'items.*.jumlah' => 'required|integer|min:1',
            'items.*.harga_beli' => 'required|integer|min:0',
        ], [
            'items.required' => 'Minimal harus ada 1 produk barang masuk.',
            'items.min' => 'Minimal harus ada 1 produk barang masuk.',
            'items.*.produk_id.required' => 'Produk pada rincian item wajib dipilih.',
            'items.*.produk_id.distinct' => 'Terdapat produk yang dipilih lebih dari satu kali dalam satu faktur.',
            'items.*.produk_id.exists' => 'Salah satu produk tidak ditemukan.',
            'items.*.jumlah.required' => 'Jumlah barang masuk wajib diisi.',
            'items.*.jumlah.min' => 'Jumlah barang masuk minimal 1.',
            'items.*.harga_beli.required' => 'Harga beli wajib diisi.',
            'items.*.harga_beli.min' => 'Harga beli tidak boleh bernilai negatif.',
        ]);

        try {
            $result = DB::transaction(function () use ($validated, $barangMasuk) {
                $existingDetails = $barangMasuk->details()
                    ->with('produk:id,nama_produk,kode_produk')
                    ->get();

                $oldQtyMap = [];
                $namaProdukMap = [];
                foreach ($existingDetails as $detail) {
                    $pid = (int) $detail->produk_id;
                    $oldQtyMap[$pid] = (int) $detail->jumlah;
                    $namaProdukMap[$pid] = $detail->produk?->nama_produk ?? "ID #{$pid}";
                }

                $totalItem = 0;
                $totalHarga = 0;
                $hargaDiperbarui = 0;
                $newQtyMap = [];
                $preparedDetails = [];

                foreach ($validated['items'] as $item) {
                    $pid = (int) $item['produk_id'];
                    $jumlah = (int) $item['jumlah'];
                    $hargaBeli = (int) $item['harga_beli'];
                    $subtotal = $jumlah * $hargaBeli;

                    $totalItem += $jumlah;
                    $totalHarga += $subtotal;
                    $newQtyMap[$pid] = $jumlah;
                    $preparedDetails[$pid] = [
                        'produk_id' => $pid,
                        'jumlah' => $jumlah,
                        'harga_beli' => $hargaBeli,
                        'subtotal' => $subtotal,
                    ];
                }

                $affectedIds = array_values(array_unique(array_merge(array_keys($oldQtyMap), array_keys($newQtyMap))));
                sort($affectedIds);

                foreach ($affectedIds as $pid) {
                    $oldQty = $oldQtyMap[$pid] ?? 0;
                    $newQty = $newQtyMap[$pid] ?? 0;
                    $delta = $newQty - $oldQty;

                    $produk = Produk::whereKey($pid)->lockForUpdate()->firstOrFail();
                    $namaProduk = $namaProdukMap[$pid] ?? $produk->nama_produk;

                    if (isset($preparedDetails[$pid]) && (int) $produk->harga_beli !== $preparedDetails[$pid]['harga_beli']) {
                        $produk->update(['harga_beli' => $preparedDetails[$pid]['harga_beli']]);
                        $hargaDiperbarui++;
                    }

                    if ($delta === 0) {
                        continue;
                    }

                    $stok = StokProduk::where('produk_id', $pid)
                        ->lockForUpdate()
                        ->first();
                    $stokSaatIni = $stok ? (int) $stok->stok_sekarang : 0;

                    if ($delta < 0 && (!$stok || ($stokSaatIni + $delta) < 0)) {
                        throw new RuntimeException(
                            "Perubahan ditolak! Stok produk \"{$namaProduk}\" saat ini ({$stokSaatIni}) tidak mencukupi untuk dikurangi sebanyak " . abs($delta) . "."
                        );
                    }

                    if ($delta > 0) {
                        if ($stok) {
                            $stok->increment('stok_sekarang', $delta);
                        } else {
                            StokProduk::create([
                                'produk_id' => $pid,
                                'stok_awal' => 0,
                                'stok_sekarang' => $delta,
                                'stok_minimum' => 5,
                            ]);
                        }
                    } else {
                        $stok->decrement('stok_sekarang', abs($delta));
                    }
                }

                $barangMasuk->details()->delete();
                foreach ($preparedDetails as $detail) {
                    DetailBarangMasuk::create([
                        'barang_masuk_id' => $barangMasuk->id,
                        'produk_id' => $detail['produk_id'],
                        'jumlah' => $detail['jumlah'],
                        'harga_beli' => $detail['harga_beli'],
                        'subtotal' => $detail['subtotal'],
                    ]);
                }

                $barangMasuk->update([
                    'total_item' => $totalItem,
                    'total_harga' => $totalHarga,
                ]);

                return [
                    'transaksi' => $barangMasuk->fresh()->load([
                        'supplier:id,kode_supplier,nama_supplier,nama_kontak,no_hp,alamat',
                        'user:id,name',
                        'details.produk:id,kode_produk,nama_produk,satuan_id,harga_beli,gambar_produk',
                        'details.produk.satuan:id,nama_satuan',
                    ]),
                    'harga_diperbarui' => $hargaDiperbarui,
                ];
            });

            $pesan = 'Rincian item barang masuk berhasil diperbarui dan stok telah disesuaikan.';
            if ($result['harga_diperbarui'] > 0) {
                $pesan .= " ({$result['harga_diperbarui']} harga beli produk otomatis diperbarui.)";
            }

            return response()->json([
                'success' => true,
                'message' => $pesan,
                'data' => $result['transaksi'],
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal memperbarui rincian barang masuk.',
            ], 422);
        }
    }
    // 6. Hapus / Batalkan Transaksi + Kembalikan Stok (Tolak jika stok akan menjadi minus)
    public function destroy(BarangMasuk $barangMasuk)
    {
        try {
            DB::transaction(function () use ($barangMasuk) {
                $details = $barangMasuk->details()
                    ->with('produk:id,nama_produk,kode_produk')
                    ->orderBy('produk_id')
                    ->get();
                foreach ($details as $detail) {
                    $stok = StokProduk::where('produk_id', $detail->produk_id)
                        ->lockForUpdate()
                        ->first();
                    $namaProduk = $detail->produk?->nama_produk ?? "ID #{$detail->produk_id}";
                    $stokSaatIni = $stok ? (int) $stok->stok_sekarang : 0;
                    if (!$stok || $stokSaatIni < (int) $detail->jumlah) {
                        throw new RuntimeException(
                            "Transaksi tidak dapat dihapus! Stok produk \"{$namaProduk}\" saat ini ({$stokSaatIni}) lebih kecil dari jumlah barang masuk di faktur ({$detail->jumlah})."
                        );
                    }
                    $stok->decrement('stok_sekarang', (int) $detail->jumlah);
                }
                // Hapus header faktur (baris detail_barang_masuk otomatis terhapus via cascadeOnDelete)
                $barangMasuk->delete();
            });
            return response()->json([
                'success' => true,
                'message' => 'Transaksi barang masuk berhasil dihapus dan stok telah dikembalikan.',
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal menghapus transaksi barang masuk.',
            ], 422);
        }
    }
}
