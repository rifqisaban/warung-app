<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pintu tunggal alat chatbot: daftar alat sesuai peran pengguna, lalu menjalankannya dengan aman.
 *
 * - Hak akses mengikuti menu aplikasi: kasir hanya stok, penjualan, transaksi, pelanggan & tagihan;
 *   admin juga keuangan, pembelian, pemasok, karyawan, dan log aktivitas. Kasir tidak menerima definisi
 *   alat admin, dan kalau LLM tetap memanggilnya, permintaan ditolak di sini.
 * - SEMUA alat hanya membaca. Di PostgreSQL alat dijalankan dalam transaksi READ ONLY, jadi perintah
 *   tulis (kalau suatu saat ada bug) ditolak oleh database sendiri.
 * - Kesalahan saat mengambil data tidak membuat chatbot error: LLM menerima pesan singkat dan pengguna
 *   diberi tahu datanya gagal diambil.
 */
class ChatTools
{
    /** Alat yang boleh dipakai kasir. Sisanya khusus admin. */
    private const KASIR_TOOLS = [
        'cari_barang', 'barang_menipis', 'barang_habis', 'ringkasan_stok',
        'ringkasan_penjualan', 'barang_terlaris', 'daftar_transaksi', 'detail_transaksi',
        'data_pelanggan', 'tagihan_belum_lunas',
    ];

    public function __construct(private StoreTools $stock, private BusinessTools $business) {}

    /** Definisi alat (format function calling Groq/OpenAI) yang boleh dipakai pengguna ini. */
    public function definitions(User $user): array
    {
        $business = collect($this->business->definitions())
            ->map(fn (array $d, string $name) => [
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'description' => $d[0],
                    'parameters' => ['type' => 'object', 'properties' => (object) $d[1], 'required' => $d[2] ?? []],
                ],
            ])->values()->all();

        return collect([...$this->stock->definitions(), ...$business])
            ->filter(fn (array $t) => $this->allowed($user, $t['function']['name']))
            ->values()->all();
    }

    public function allowed(User $user, string $tool): bool
    {
        return $user->role === 'admin' || in_array($tool, self::KASIR_TOOLS, true);
    }

    /** Menjalankan satu alat untuk pengguna ini. Hasilnya array yang dikirim balik ke LLM sebagai JSON. */
    public function run(User $user, string $name, array $arguments): array
    {
        $stockTools = collect($this->stock->definitions())->pluck('function.name')->all();
        $businessTools = array_keys($this->business->definitions());

        if (! in_array($name, [...$stockTools, ...$businessTools], true)) {
            return ['error' => 'Alat tidak dikenal.'];
        }
        if (! $this->allowed($user, $name)) {
            return ['error' => 'Tidak diizinkan: data ini hanya bisa dilihat oleh admin.'];
        }

        $call = fn () => in_array($name, $stockTools, true)
            ? $this->stock->run($name, $arguments)
            : $this->business->run($name, $arguments);

        try {
            return $this->readOnly($call);
        } catch (\Throwable $e) {
            Log::warning('Alat chatbot gagal', ['tool' => $name, 'error' => class_basename($e)]);

            return ['error' => 'Data gagal diambil. Minta pengguna mencoba lagi atau membuka menu terkait.'];
        }
    }

    /**
     * Jalankan dalam transaksi READ ONLY (PostgreSQL). SET TRANSACTION harus jadi perintah pertama
     * transaksi, jadi hanya dipakai kalau belum ada transaksi terbuka (mis. bukan di dalam tes).
     */
    private function readOnly(\Closure $call): array
    {
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() > 0) {
            return $call();
        }

        return DB::transaction(function () use ($call) {
            DB::statement('SET TRANSACTION READ ONLY');

            return $call();
        });
    }
}
