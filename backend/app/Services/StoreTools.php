<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Alat" yang boleh dipanggil LLM chatbot. Semuanya hanya membaca, dan mengikuti hak akses di aplikasi:
 * keuangan dan pembelian khusus admin. Nama pelanggan dikirim sebagai kode (lihat CustomerAlias).
 * Status stok sama dengan halaman Stok: habis (stok <= 0), menipis (stok <= min_stock), aman.
 */
class StoreTools
{
    private const LIST_LIMIT = 20;

    private const MATCH_LIMIT = 8;

    private const MAX_RANGE_DAYS = 366;

    private const ADMIN_ONLY = ['laporan_keuangan', 'ringkasan_pembelian'];

    /** Saran restok: kecepatan jual dihitung dari sekian hari terakhir. */
    private const SALES_WINDOW_DAYS = 30;

    /** Barang yang diperkirakan habis kurang dari sekian hari ikut disarankan, walau belum di bawah stok minimum. */
    private const RUNNING_OUT_DAYS = 7;

    /** Jumlah yang disarankan dibeli cukup untuk sekian hari, ditambah stok minimum. */
    private const RESTOCK_TARGET_DAYS = 14;

    public function __construct(private FinanceService $finance, private CustomerAlias $alias) {}

    public function definitions(bool $isAdmin = false): array
    {
        $tool = fn (string $name, string $description, array $properties = [], array $required = []) => [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required],
            ],
        ];

        $range = [
            'dari' => ['type' => 'string', 'description' => 'Tanggal awal, format YYYY-MM-DD'],
            'sampai' => ['type' => 'string', 'description' => 'Tanggal akhir (ikut dihitung), format YYYY-MM-DD'],
        ];

        $tools = [
            $tool(
                'cari_barang',
                'Cari barang di toko berdasarkan nama. Mengembalikan sisa stok, satuan, stok minimum, status (aman/menipis/habis), dan harga jual.',
                ['kata_kunci' => ['type' => 'string', 'description' => 'Nama atau sebagian nama barang, mis. "beras" atau "minyak goreng"']],
                ['kata_kunci'],
            ),
            $tool('barang_menipis', 'Daftar barang yang stoknya menipis (sisa masih ada tapi sudah di batas minimum atau di bawahnya).'),
            $tool('barang_habis', 'Daftar barang yang stoknya sudah habis (0).'),
            $tool('ringkasan_stok', 'Jumlah jenis barang aktif beserta rinciannya: aman, menipis, dan habis.'),
            $tool(
                'ringkasan_penjualan',
                'Penjualan pada rentang tanggal apa pun: total rupiah, jumlah transaksi, yang sudah dan belum lunas, serta rincian per hari (rentang sampai 31 hari).',
                $range,
                ['dari', 'sampai'],
            ),
            $tool('barang_terlaris', 'Barang paling banyak terjual pada rentang tanggal: jumlah terjual dan omzet.', $range, ['dari', 'sampai']),
            $tool(
                'tagihan_pelanggan',
                'Pelanggan yang belum lunas beserta sisa tagihannya, dan jumlah pelanggan terdaftar. Isi "nama" untuk mencari satu pelanggan.',
                ['nama' => ['type' => 'string', 'description' => 'Opsional: nama atau sebagian nama pelanggan, atau kode seperti [PLG3]']],
            ),
            $tool('saran_restok', 'Saran barang yang perlu dibeli lagi dan jumlahnya, berdasarkan sisa stok, stok minimum, dan kecepatan terjual.'),
            $tool('ringkasan_harian', 'Ringkasan kondisi toko hari ini: penjualan, barang terlaris, stok, saran restok, tagihan; untuk admin juga kas dan laba.'),
        ];

        if ($isAdmin) {
            $tools[] = $tool(
                'laporan_keuangan',
                'Laporan keuangan pada rentang tanggal: penjualan, laba kotor, laba usaha, biaya operasional, kas masuk dan keluar, saldo kas, piutang, pengeluaran per kategori.',
                $range,
                ['dari', 'sampai'],
            );
            $tools[] = $tool('ringkasan_pembelian', 'Pembelian dari pemasok pada rentang tanggal, dan utang yang belum dibayar ke pemasok.', $range, ['dari', 'sampai']);
        }

        return $tools;
    }

    /** Menjalankan satu alat. Hasilnya array yang dikirim balik ke LLM sebagai JSON. */
    public function run(string $name, array $arguments, bool $isAdmin = false): array
    {
        // Dicek lagi di sini walau alatnya tidak ditawarkan ke kasir
        if (in_array($name, self::ADMIN_ONLY, true) && ! $isAdmin) {
            return ['error' => 'Data ini hanya boleh dilihat admin.'];
        }

        return match ($name) {
            'cari_barang' => $this->findProducts((string) ($arguments['kata_kunci'] ?? '')),
            'barang_menipis' => $this->lowStock(),
            'barang_habis' => $this->outOfStock(),
            'ringkasan_stok' => $this->summary(),
            'ringkasan_penjualan' => $this->sales(...$this->range($arguments)),
            'barang_terlaris' => $this->bestSellers(...$this->range($arguments)),
            'tagihan_pelanggan' => $this->unpaid((string) ($arguments['nama'] ?? '')),
            'saran_restok' => $this->restock(),
            'ringkasan_harian' => $this->daily($isAdmin),
            'laporan_keuangan' => $this->financeReport(...$this->range($arguments)),
            'ringkasan_pembelian' => $this->purchases(...$this->range($arguments)),
            default => ['error' => 'Alat tidak dikenal.'],
        };
    }

    private function active(): Builder
    {
        return Product::query()->active();
    }

    private function row(Product $p): array
    {
        return [
            'nama' => $p->name,
            'stok' => $p->stock,
            'satuan' => $p->unit,
            'stok_minimum' => $p->min_stock,
            'status' => match (true) {
                $p->stock <= 0 => 'habis',
                $p->stock <= $p->min_stock => 'menipis',
                default => 'aman',
            },
            'harga_jual' => $p->sell_price,
        ];
    }

    private function findProducts(string $query): array
    {
        $tokens = collect(preg_split('/\s+/', mb_strtolower(preg_replace('/[^\p{L}\p{N}\s.]/u', ' ', mb_substr($query, 0, 80)))))
            ->filter(fn ($t) => mb_strlen($t) >= 2)
            ->values();

        if ($tokens->isEmpty()) {
            return ['error' => 'Kata kunci kosong. Minta pengguna menyebut nama barang.'];
        }

        // Semua kata harus ada di nama barang; kalau tidak ada yang cocok, longgarkan jadi salah satu kata
        $products = $this->search($tokens, all: true);
        $loose = false;
        if ($products->isEmpty()) {
            $products = $this->search($tokens, all: false);
            $loose = $products->isNotEmpty();
        }

        return [
            'jumlah_ditemukan' => $products->count(),
            'barang' => $products->take(self::MATCH_LIMIT)->map(fn (Product $p) => $this->row($p))->values()->all(),
            ...($loose ? ['catatan' => 'Tidak ada yang cocok persis; ini barang dengan nama mirip.'] : []),
        ];
    }

    private function search(Collection $tokens, bool $all): Collection
    {
        return $this->active()
            ->where(function ($q) use ($tokens, $all) {
                foreach ($tokens as $token) {
                    $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $token).'%';
                    $all ? $q->where('name', 'ilike', $like) : $q->orWhere('name', 'ilike', $like);
                }
            })
            ->orderBy('name')
            ->get();
    }

    private function lowStock(): array
    {
        $low = $this->active()->where('stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->orderBy('stock')->orderBy('name');

        return [
            'jumlah_menipis' => (clone $low)->count(),
            'jumlah_habis' => $this->active()->where('stock', '<=', 0)->count(),
            'barang' => $low->limit(self::LIST_LIMIT)->get()->map(fn (Product $p) => $this->row($p))->all(),
        ];
    }

    private function outOfStock(): array
    {
        $out = $this->active()->where('stock', '<=', 0)->orderBy('name');

        return [
            'jumlah_habis' => (clone $out)->count(),
            'barang' => $out->limit(self::LIST_LIMIT)->get()->map(fn (Product $p) => $this->row($p))->all(),
        ];
    }

    private function summary(): array
    {
        $all = $this->active()->count();
        $out = $this->active()->where('stock', '<=', 0)->count();
        $low = $this->active()->where('stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count();

        return ['jumlah_jenis' => $all, 'aman' => $all - $out - $low, 'menipis' => $low, 'habis' => $out];
    }

    /**
     * Rentang tanggal dari argumen LLM. Tanggal rusak atau kosong jadi hari ini.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(array $arguments): array
    {
        $today = CarbonImmutable::now(Sale::TIMEZONE)->startOfDay();
        $parse = function (mixed $value) use ($today): CarbonImmutable {
            if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $today;
            }

            return CarbonImmutable::createFromFormat('!Y-m-d', $value, Sale::TIMEZONE);
        };

        $from = $parse($arguments['dari'] ?? null);
        $to = $parse($arguments['sampai'] ?? null);
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > self::MAX_RANGE_DAYS) {
            $from = $to->subDays(self::MAX_RANGE_DAYS);
        }

        return [$from, $to];
    }

    private function sales(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $date = Sale::localDateSql('sales.created_at');
        $query = fn () => DB::table('sales')
            ->where('payment_status', '<>', 'batal')
            ->whereRaw("{$date} between ? and ?", [$from->toDateString(), $to->toDateString()]);

        $total = $query()->selectRaw("
            count(*) as jumlah,
            coalesce(sum(total), 0) as total,
            count(*) filter (where payment_status = 'belum_lunas') as belum_lunas,
            coalesce(sum(total - paid_amount) filter (where payment_status = 'belum_lunas'), 0) as sisa
        ")->first();

        $result = [
            'dari' => $from->toDateString(),
            'sampai' => $to->toDateString(),
            'total_penjualan' => (int) $total->total,
            'jumlah_transaksi' => (int) $total->jumlah,
            'transaksi_belum_lunas' => (int) $total->belum_lunas,
            'sisa_belum_dibayar' => (int) $total->sisa,
        ];

        if ($from->diffInDays($to) <= 31) {
            $result['per_hari'] = $query()
                ->selectRaw("{$date} as tanggal, count(*) as jumlah, sum(total) as total")
                ->groupByRaw($date)
                ->orderByRaw($date)
                ->get()
                ->map(fn ($r) => ['tanggal' => $r->tanggal, 'jumlah_transaksi' => (int) $r->jumlah, 'total' => (int) $r->total])
                ->all();
        }

        return $result;
    }

    private function bestSellers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.payment_status', '<>', 'batal')
            ->whereRaw(Sale::localDateSql('sales.created_at').' between ? and ?', [$from->toDateString(), $to->toDateString()])
            ->groupBy('sale_items.product_id')
            ->selectRaw('max(sale_items.product_name) as nama, max(sale_items.unit) as satuan, sum(sale_items.qty) as terjual, sum(sale_items.subtotal) as omzet')
            ->orderByDesc('terjual')
            ->orderByDesc('omzet')
            ->limit(10)
            ->get();

        return [
            'dari' => $from->toDateString(),
            'sampai' => $to->toDateString(),
            'barang' => $rows->map(fn ($r) => ['nama' => $r->nama, 'satuan' => $r->satuan, 'terjual' => (int) $r->terjual, 'omzet' => (int) $r->omzet])->all(),
        ];
    }

    private function unpaid(string $name): array
    {
        $name = trim(mb_substr($name, 0, 80));

        $rows = DB::table('sales')
            ->join('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sales.payment_status', 'belum_lunas')
            ->when($name !== '', function ($q) use ($name) {
                if (preg_match('/PLG(\d+)/', $name, $m)) {
                    return $q->where('customers.id', (int) $m[1]);
                }

                return $q->where('customers.name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $name).'%');
            })
            ->groupBy('customers.id')
            ->selectRaw('customers.id, count(*) as transaksi, sum(sales.total - sales.paid_amount) as sisa')
            ->orderByDesc('sisa')
            ->get();

        return [
            'jumlah_pelanggan_terdaftar' => Customer::count(),
            'jumlah_pelanggan_belum_lunas' => $rows->count(),
            'total_sisa_tagihan' => (int) $rows->sum('sisa'),
            'pelanggan' => $rows->take(self::LIST_LIMIT)->map(fn ($r) => [
                'nama' => $this->alias->code($r->id),
                'sisa_tagihan' => (int) $r->sisa,
                'transaksi_belum_lunas' => (int) $r->transaksi,
            ])->values()->all(),
        ];
    }

    /** Angkanya sama dengan halaman Keuangan karena memakai FinanceService yang sama. */
    private function financeReport(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $report = $this->finance->rangeReport(
            CarbonImmutable::parse($from->toDateString()),
            CarbonImmutable::parse($to->toDateString()),
        );
        $keys = ['penjualan', 'jumlah_transaksi', 'hpp', 'laba_kotor', 'biaya_operasional', 'laba_usaha',
            'kas_masuk', 'kas_keluar', 'arus_kas_bersih', 'saldo_awal', 'saldo_akhir', 'piutang'];

        return [
            'dari' => $from->toDateString(),
            'sampai' => $to->toDateString(),
            'ringkasan' => array_intersect_key($report['summary'], array_flip($keys)),
            'pengeluaran_per_kategori' => $report['charts']['expense_by_category'],
        ];
    }

    private function purchases(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $inRange = Purchase::query()
            ->whereNull('cancelled_at')
            ->whereBetween('purchase_date', [$from->toDateString(), $to->toDateString()]);

        // Utang dihitung dari semua faktur yang belum batal, tidak hanya yang di rentang ini
        $debts = DB::table('purchases')
            ->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')
            ->leftJoinSub(
                DB::table('purchase_payments')->selectRaw('purchase_id, sum(amount) as dibayar')->groupBy('purchase_id'),
                'bayar',
                'bayar.purchase_id',
                '=',
                'purchases.id',
            )
            ->whereNull('purchases.cancelled_at')
            ->whereRaw('purchases.total > coalesce(bayar.dibayar, 0)')
            ->groupBy('suppliers.id', 'suppliers.name')
            ->selectRaw('suppliers.name as pemasok, count(*) as faktur, sum(purchases.total - coalesce(bayar.dibayar, 0)) as sisa')
            ->orderByDesc('sisa')
            ->get();

        return [
            'dari' => $from->toDateString(),
            'sampai' => $to->toDateString(),
            'jumlah_faktur' => (clone $inRange)->count(),
            'total_pembelian' => (int) (clone $inRange)->sum('total'),
            'total_utang_ke_pemasok' => (int) $debts->sum('sisa'),
            'utang_per_pemasok' => $debts->take(self::LIST_LIMIT)
                ->map(fn ($r) => ['pemasok' => $r->pemasok, 'faktur_belum_lunas' => (int) $r->faktur, 'sisa_utang' => (int) $r->sisa])
                ->values()->all(),
        ];
    }

    private function restock(): array
    {
        $today = CarbonImmutable::now(Sale::TIMEZONE);
        $sold = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.payment_status', '<>', 'batal')
            ->whereRaw(Sale::localDateSql('sales.created_at').' between ? and ?', [
                $today->subDays(self::SALES_WINDOW_DAYS - 1)->toDateString(), $today->toDateString(),
            ])
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id, sum(sale_items.qty) as qty')
            ->pluck('qty', 'product_id');

        $items = $this->active()->get()->map(function (Product $p) use ($sold) {
            $qty = (int) ($sold[$p->id] ?? 0);
            $perDay = $qty / self::SALES_WINDOW_DAYS;
            $daysLeft = $p->stock <= 0 ? 0 : ($perDay > 0 ? (int) floor($p->stock / $perDay) : null);

            if ($p->stock > $p->min_stock && ($daysLeft === null || $daysLeft >= self::RUNNING_OUT_DAYS)) {
                return null;
            }

            $target = max((int) ceil($perDay * self::RESTOCK_TARGET_DAYS) + $p->min_stock, $p->min_stock * 2);

            return [
                'nama' => $p->name,
                'satuan' => $p->unit,
                'stok' => $p->stock,
                'stok_minimum' => $p->min_stock,
                'terjual_30_hari' => $qty,
                'perkiraan_hari_sampai_habis' => $daysLeft,
                'saran_beli' => max($target - $p->stock, 1),
            ];
        })
            // Yang paling cepat habis di atas; yang belum pernah terjual di bawah
            ->filter()
            ->sortBy(fn (array $i) => [$i['perkiraan_hari_sampai_habis'] ?? PHP_INT_MAX, $i['stok']])
            ->values();

        return [
            'jumlah_perlu_restok' => $items->count(),
            'dasar_hitungan' => 'Penjualan '.self::SALES_WINDOW_DAYS.' hari terakhir; saran beli cukup untuk sekitar '.self::RESTOCK_TARGET_DAYS.' hari.',
            'barang' => $items->take(self::LIST_LIMIT)->all(),
        ];
    }

    /** Tanpa nama pelanggan: untuk tagihan hanya jumlah dan totalnya. */
    private function daily(bool $isAdmin): array
    {
        $today = CarbonImmutable::now(Sale::TIMEZONE)->startOfDay();
        $now = $this->sales($today, $today);
        $before = $this->sales($today->subDay(), $today->subDay());
        $stock = $this->summary();
        $restock = $this->restock();
        $debt = $this->unpaid('');

        $result = [
            'tanggal' => $today->toDateString(),
            'penjualan_hari_ini' => ['total' => $now['total_penjualan'], 'jumlah_transaksi' => $now['jumlah_transaksi']],
            'penjualan_kemarin' => ['total' => $before['total_penjualan'], 'jumlah_transaksi' => $before['jumlah_transaksi']],
            'barang_terlaris_hari_ini' => array_slice($this->bestSellers($today, $today)['barang'], 0, 3),
            'stok' => ['habis' => $stock['habis'], 'menipis' => $stock['menipis']],
            'perlu_restok' => ['jumlah' => $restock['jumlah_perlu_restok'], 'teratas' => array_slice($restock['barang'], 0, 5)],
            'tagihan_belum_lunas' => ['jumlah_pelanggan' => $debt['jumlah_pelanggan_belum_lunas'], 'total' => $debt['total_sisa_tagihan']],
        ];

        if ($isAdmin) {
            $finance = $this->financeReport($today, $today)['ringkasan'];
            $result['keuangan_hari_ini'] = array_intersect_key($finance, array_flip(['kas_masuk', 'kas_keluar', 'laba_usaha']));
        }

        return $result;
    }
}
