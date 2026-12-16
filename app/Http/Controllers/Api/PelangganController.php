<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pelanggan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PelangganController extends Controller
{
    public function index(Request $request)
    {
        $query = Pelanggan::latest('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('nama_pelanggan', 'like', "%{$search}%")
                    ->orWhere('kode_pelanggan', 'like', "%{$search}%")
                    ->orWhere('no_hp', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('alamat', 'like', "%{$search}%");
            });
        }

        $daftarPelanggan = $query->get();
        $totalPelanggan = Pelanggan::count();
        $denganKontak = Pelanggan::whereNotNull('no_hp')
            ->where('no_hp', '!=', '')
            ->count();

        return response()->json([
            'success' => true,
            'data' => $daftarPelanggan,
            'ringkasan' => [
                'total_pelanggan' => $totalPelanggan,
                'dengan_kontak' => $denganKontak,
            ],
        ], 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'kode_pelanggan' => 'required|string|max:50|unique:pelanggan,kode_pelanggan',
            'nama_pelanggan' => 'required|string|max:255',
            'no_hp' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'alamat' => 'nullable|string',
        ], [
            'kode_pelanggan.required' => 'Kode pelanggan wajib diisi.',
            'kode_pelanggan.unique' => 'Kode pelanggan ini sudah digunakan.',
            'nama_pelanggan.required' => 'Nama pelanggan wajib diisi.',
            'no_hp.max' => 'Nomor HP maksimal 20 karakter.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        $pelanggan = Pelanggan::create([
            'kode_pelanggan' => strtoupper(trim($validated['kode_pelanggan'])),
            'nama_pelanggan' => trim($validated['nama_pelanggan']),
            'no_hp' => isset($validated['no_hp']) && trim($validated['no_hp']) !== '' ? trim($validated['no_hp']) : null,
            'email' => isset($validated['email']) && trim($validated['email']) !== '' ? trim($validated['email']) : null,
            'alamat' => isset($validated['alamat']) && trim($validated['alamat']) !== '' ? trim($validated['alamat']) : null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Data pelanggan baru berhasil disimpan.',
            'data' => $pelanggan,
        ], 201);
    }

    public function show(Pelanggan $pelanggan)
    {
        return response()->json([
            'success' => true,
            'data' => $pelanggan,
        ], 200);
    }

    public function update(Request $request, Pelanggan $pelanggan)
    {
        $validated = $request->validate([
            'kode_pelanggan' => [
                'required',
                'string',
                'max:50',
                Rule::unique('pelanggan', 'kode_pelanggan')->ignore($pelanggan->id),
            ],
            'nama_pelanggan' => 'required|string|max:255',
            'no_hp' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'alamat' => 'nullable|string',
        ], [
            'kode_pelanggan.required' => 'Kode pelanggan wajib diisi.',
            'kode_pelanggan.unique' => 'Kode pelanggan ini sudah dipakai pelanggan lain.',
            'nama_pelanggan.required' => 'Nama pelanggan wajib diisi.',
            'no_hp.max' => 'Nomor HP maksimal 20 karakter.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        $pelanggan->update([
            'kode_pelanggan' => strtoupper(trim($validated['kode_pelanggan'])),
            'nama_pelanggan' => trim($validated['nama_pelanggan']),
            'no_hp' => isset($validated['no_hp']) && trim($validated['no_hp']) !== '' ? trim($validated['no_hp']) : null,
            'email' => isset($validated['email']) && trim($validated['email']) !== '' ? trim($validated['email']) : null,
            'alamat' => isset($validated['alamat']) && trim($validated['alamat']) !== '' ? trim($validated['alamat']) : null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Data pelanggan berhasil diperbarui.',
            'data' => $pelanggan->fresh(),
        ], 200);
    }

    public function destroy(Pelanggan $pelanggan)
    {
        $pelanggan->delete();

        return response()->json([
            'success' => true,
            'message' => 'Data pelanggan berhasil dihapus.',
        ], 200);
    }
}
