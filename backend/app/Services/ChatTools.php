<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pintu tunggal alat chatbot: daftar alat sesuai peran pengguna, lalu menjalankannya dengan aman.
 *
 * Sumber alat:
 * - StoreTools: stok, penjualan per hari, barang terlaris, tagihan pelanggan, saran restok, ringkasan harian,
 *   laporan keuangan & ringkasan pembelian (khusus admin).
 * - BusinessTools: daftar & rincian transaksi, daftar pelanggan, catatan kas, faktur pembelian, pemasok,
 *   karyawan, log aktivitas (yang tidak ada di StoreTools).
 *
 * Aturan:
 * - Hak akses mengikuti menu aplikasi. KASIR_TOOLS adalah daftar izin (default ditolak): alat baru yang
 *   lupa didaftarkan otomatis hanya untuk admin. Kasir tidak menerima definisi alat admin, dan kalau LLM
 *   tetap memanggilnya, permintaan ditolak di sini.
 * - SEMUA alat hanya membaca. Di PostgreSQL alat dijalankan dalam transaksi READ ONLY, jadi perintah
 *   tulis (kalau suatu saat ada bug) ditolak oleh database sendiri.
 * - Kesalahan saat mengambil data tidak membuat chatbot error: LLM menerima pesan singkat.
 */
class ChatTools
{
    /** Alat yang boleh dipakai kasir. Sisanya khusus admin. */
    private const KASIR_TOOLS = [
        // StoreTools
        'cari_barang', 'barang_menipis', 'barang_habis', 'ringkasan_stok', 'ringkasan_penjualan',
        'barang_terlaris', 'tagihan_pelanggan', 'saran_restok', 'ringkasan_harian',
        // BusinessTools
        'daftar_transaksi', 'detail_transaksi', 'data_pelanggan',
    ];

    public const NOT_ALLOWED = 'Data ini hanya boleh dilihat admin.';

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

        return collect([...$this->stock->definitions($this->isAdmin($user)), ...$business])
            ->filter(fn (array $t) => $this->allowed($user, $t['function']['name']))
            ->values()->all();
    }

    public function allowed(User $user, string $tool): bool
    {
        return $this->isAdmin($user) || in_array($tool, self::KASIR_TOOLS, true);
    }

    /** Menjalankan satu alat untuk pengguna ini. Hasilnya array yang dikirim balik ke LLM sebagai JSON. */
    public function run(User $user, string $name, array $arguments): array
    {
        $stockTools = collect($this->stock->definitions(true))->pluck('function.name')->all();
        $businessTools = array_keys($this->business->definitions());

        if (! in_array($name, [...$stockTools, ...$businessTools], true)) {
            return ['error' => 'Alat tidak dikenal.'];
        }
        if (! $this->allowed($user, $name)) {
            return ['error' => self::NOT_ALLOWED];
        }

        $call = fn () => in_array($name, $stockTools, true)
            ? $this->stock->run($name, $arguments, $this->isAdmin($user))
            : $this->business->run($name, $arguments);

        try {
            return $this->readOnly($call);
        } catch (\Throwable $e) {
            Log::warning('Alat chatbot gagal', ['tool' => $name, 'error' => class_basename($e)]);

            return ['error' => 'Data gagal diambil. Minta pengguna mencoba lagi atau membuka menu terkait.'];
        }
    }

    private function isAdmin(User $user): bool
    {
        return $user->role === 'admin';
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
