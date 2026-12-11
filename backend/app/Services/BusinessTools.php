<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Alat" chatbot untuk data usaha: penjualan, pelanggan, keuangan, pembelian, pemasok, karyawan, log.
 *
 * Aturan:
 * - HANYA MEMBACA. Tidak ada alat yang menambah, mengubah, atau menghapus data
 *   (ChatTools juga menjalankannya di transaksi database READ ONLY).
 * - Hanya kolom seperlunya yang dikirim ke LLM: tanpa password, 2FA, email login, nomor HP,
 *   alamat, IP, atau user agent.
 * - Daftar dibatasi (LIST_LIMIT) dan selalu disertai jumlah totalnya, supaya jawaban tetap ringkas.
 * - Angka keuangan memakai FinanceService yang sama dengan halaman Keuangan, jadi hasilnya sama.
 */
class BusinessTools
{
    private const LIST_LIMIT = 20;

    private const MAX_RANGE_DAYS = 366;

    private const SALE_STATUS = ['lunas' => 'Lunas', 'belum_lunas' => 'Belum Lunas', 'batal' => 'Dibatalkan'];

    private const RECEIPT_STATUS = ['belum_diterima' => 'Belum diterima', 'diterima_sebagian' => 'Diterima sebagian', 'diterima' => 'Diterima lengkap'];

    private const PURCHASE_PAYMENT = ['belum_bayar' => 'Belum dibayar', 'sebagian' => 'Dibayar sebagian', 'lunas' => 'Lunas'];

    public function __construct(private FinanceService $finance) {}

    /** Definisi alat (format function calling). Kunci = nama alat. */
    public function definitions(): array
    {
        // Deskripsi sengaja pendek: definisi alat ikut dikirim di setiap permintaan (kuota token Groq per menit)
        $range = [
            'mulai' => ['type' => 'string', 'description' => 'YYYY-MM-DD, bawaan hari ini'],
            'sampai' => ['type' => 'string', 'description' => 'YYYY-MM-DD inklusif, bawaan = mulai'],
        ];
        $text = fn (string $d) => ['type' => 'string', 'description' => $d];

        return [
            'ringkasan_penjualan' => ['Ringkasan penjualan kasir pada rentang tanggal: jumlah transaksi, total penjualan, sudah dibayar, belum lunas, dibatalkan, dan rincian per metode bayar.', $range],
            'barang_terlaris' => ['Barang paling laku pada rentang tanggal, diurutkan dari omzet terbesar.', $range + ['batas' => ['type' => 'integer', 'description' => 'Jumlah barang yang ditampilkan, 1-20 (bawaan 5).']]],
            'daftar_transaksi' => ['Daftar transaksi kasir (nota) pada rentang tanggal, terbaru dulu. Bisa disaring status dan nama pelanggan.', $range + [
                'status' => ['type' => 'string', 'enum' => ['lunas', 'belum_lunas', 'batal'], 'description' => 'Saring status (opsional).'],
                'pelanggan' => $text('Sebagian nama pelanggan (opsional).'),
            ]],
            'detail_transaksi' => ['Rincian satu transaksi kasir: barang, jumlah, harga, pembayaran, status.', ['nomor' => $text('Nomor transaksi, mis. TRX-081226-001.')], ['nomor']],
            'data_pelanggan' => ['Daftar pelanggan terdaftar beserta jumlah transaksi, total belanja, dan sisa tagihan. Bisa dicari nama.', ['kata_kunci' => $text('Sebagian nama pelanggan (opsional).')]],
            'tagihan_belum_lunas' => ['Pelanggan yang masih punya tagihan (transaksi belum lunas), dengan sisa tagihan per pelanggan.', ['pelanggan' => $text('Sebagian nama pelanggan (opsional).')]],
            'laporan_keuangan' => ['Laporan keuangan pada rentang tanggal, sama dengan halaman Keuangan: penjualan, HPP, laba, biaya operasional, kas masuk/keluar, bayar pemasok, saldo, piutang, dan pengeluaran per kategori.', $range],
            'catatan_kas' => ['Daftar catatan kas (uang masuk/keluar) pada rentang tanggal, terbaru dulu.', $range + ['arah' => ['type' => 'string', 'enum' => ['masuk', 'keluar'], 'description' => 'Saring arah kas (opsional).']]],
            'daftar_pembelian' => ['Daftar faktur pembelian ke pemasok pada rentang tanggal: total, dibayar, sisa utang, status bayar dan penerimaan barang.', $range + ['pemasok' => $text('Sebagian nama pemasok (opsional).')]],
            'utang_ke_pemasok' => ['Sisa utang toko ke pemasok (faktur pembelian yang belum lunas), per pemasok.', []],
            'data_pemasok' => ['Daftar pemasok beserta jumlah faktur, total pembelian, dan sisa utang.', ['kata_kunci' => $text('Sebagian nama pemasok (opsional).')]],
            'data_karyawan' => ['Daftar akun karyawan: nama, peran (admin/kasir), aktif atau tidak, dan terakhir login.', []],
            'log_aktivitas' => ['Log aktivitas karyawan (siapa melakukan apa) pada rentang tanggal, terbaru dulu.', $range + ['karyawan' => $text('Sebagian nama karyawan (opsional).')]],
        ];
    }

    public function run(string $name, array $a): array
    {
        return match ($name) {
            'ringkasan_penjualan' => $this->salesSummary($a),
            'barang_terlaris' => $this->topProducts($a),
            'daftar_transaksi' => $this->salesList($a),
            'detail_transaksi' => $this->saleDetail((string) ($a['nomor'] ?? '')),
            'data_pelanggan' => $this->customers((string) ($a['kata_kunci'] ?? '')),
            'tagihan_belum_lunas' => $this->receivables((string) ($a['pelanggan'] ?? '')),
            'laporan_keuangan' => $this->financeReport($a),
            'catatan_kas' => $this->cashEntries($a),
            'daftar_pembelian' => $this->purchases($a),
            'utang_ke_pemasok' => $this->supplierDebts(),
            'data_pemasok' => $this->suppliers((string) ($a['kata_kunci'] ?? '')),
            'data_karyawan' => $this->employees(),
            'log_aktivitas' => $this->activityLog($a),
        };
    }

    // ── tanggal ──────────────────────────────────────────────────────────────

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(array $a): array
    {
        $today = CarbonImmutable::now(Sale::TIMEZONE)->startOfDay();
        $parse = function ($v) {
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                return CarbonImmutable::createFromFormat('!Y-m-d', $v, Sale::TIMEZONE);
            } catch (\Throwable) {
                return null;
            }
        };

        $start = $parse($a['mulai'] ?? null) ?? $today;
        $end = $parse($a['sampai'] ?? null) ?? $start;
        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
        }
        if ($start->diffInDays($end) > self::MAX_RANGE_DAYS) {
            $start = $end->subDays(self::MAX_RANGE_DAYS);
        }

        return [$start, $end];
    }

    private function period(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return ['mulai' => $start->toDateString(), 'sampai' => $end->toDateString()];
    }

    private function like(string $text): ?string
    {
        $text = trim(mb_substr($text, 0, 60));

        return $text === '' ? null : '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $text).'%';
    }

    private function localTime($timestamp): ?string
    {
        return $timestamp ? CarbonImmutable::parse($timestamp, config('app.timezone'))->setTimezone(Sale::TIMEZONE)->format('Y-m-d H:i') : null;
    }

    // ── penjualan ────────────────────────────────────────────────────────────

    private function salesBetween(CarbonImmutable $start, CarbonImmutable $end)
    {
        return DB::table('sales as s')->whereRaw(Sale::localDateSql('s.created_at').' between ? and ?', [$start->toDateString(), $end->toDateString()]);
    }

    private function salesSummary(array $a): array
    {
        [$start, $end] = $this->range($a);

        $row = $this->salesBetween($start, $end)->selectRaw("
            count(*) filter (where s.payment_status <> 'batal') as jumlah,
            coalesce(sum(s.total) filter (where s.payment_status <> 'batal'), 0) as total,
            coalesce(sum(s.paid_amount) filter (where s.payment_status <> 'batal'), 0) as dibayar,
            count(*) filter (where s.payment_status = 'belum_lunas') as jumlah_belum_lunas,
            coalesce(sum(s.total - s.paid_amount) filter (where s.payment_status = 'belum_lunas'), 0) as sisa,
            count(*) filter (where s.payment_status = 'batal') as jumlah_batal
        ")->first();

        $methods = $this->salesBetween($start, $end)->where('s.payment_status', '<>', 'batal')
            ->groupBy('s.payment_method')->selectRaw('s.payment_method, count(*) as jumlah, sum(s.total) as total')->get()
            ->map(fn ($m) => ['metode' => Sale::METHOD_LABELS[$m->payment_method] ?? $m->payment_method, 'jumlah_transaksi' => (int) $m->jumlah, 'total' => (int) $m->total])->values();

        return [
            'periode' => $this->period($start, $end),
            'jumlah_transaksi' => (int) $row->jumlah,
            'total_penjualan' => (int) $row->total,
            'sudah_dibayar' => (int) $row->dibayar,
            'belum_lunas' => ['jumlah_transaksi' => (int) $row->jumlah_belum_lunas, 'sisa_tagihan' => (int) $row->sisa],
            'dibatalkan' => (int) $row->jumlah_batal,
            'per_metode' => $methods,
            'catatan' => 'Transaksi dibatalkan tidak dihitung di total.',
        ];
    }

    private function topProducts(array $a): array
    {
        [$start, $end] = $this->range($a);
        $limit = max(1, min(self::LIST_LIMIT, (int) ($a['batas'] ?? 5)));

        $rows = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.payment_status', '<>', 'batal')
            ->whereRaw(Sale::localDateSql('s.created_at').' between ? and ?', [$start->toDateString(), $end->toDateString()])
            ->groupBy('si.product_id')
            ->selectRaw('max(si.product_name) as nama, max(si.unit) as satuan, sum(si.qty) as qty, sum(si.subtotal) as omzet')
            ->orderByDesc('omzet')->orderByDesc('qty')
            ->limit($limit)->get()
            ->map(fn ($r) => ['nama' => $r->nama, 'terjual' => (int) $r->qty, 'satuan' => $r->satuan, 'omzet' => (int) $r->omzet]);

        return ['periode' => $this->period($start, $end), 'barang' => $rows->values()];
    }

    private function salesList(array $a): array
    {
        [$start, $end] = $this->range($a);
        $query = $this->salesBetween($start, $end)
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->when(in_array($a['status'] ?? null, array_keys(self::SALE_STATUS), true), fn ($q) => $q->where('s.payment_status', $a['status']))
            ->when($this->like((string) ($a['pelanggan'] ?? '')), fn ($q, $like) => $q->where('s.customer_name', 'ilike', $like));

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('s.created_at')->limit(self::LIST_LIMIT)
            ->get(['s.invoice_no', 's.created_at', 's.customer_name', 's.total', 's.paid_amount', 's.payment_status', 's.payment_method', 'u.name as kasir'])
            ->map(fn ($s) => [
                'nomor' => $s->invoice_no,
                'waktu' => $this->localTime($s->created_at),
                'pelanggan' => $s->customer_name ?: Sale::GENERAL_CUSTOMER,
                'total' => (int) $s->total,
                'dibayar' => (int) $s->paid_amount,
                'sisa' => $s->payment_status === 'belum_lunas' ? (int) $s->total - (int) $s->paid_amount : 0,
                'status' => self::SALE_STATUS[$s->payment_status] ?? $s->payment_status,
                'metode' => Sale::METHOD_LABELS[$s->payment_method] ?? $s->payment_method,
                'kasir' => $s->kasir,
            ]);

        return ['periode' => $this->period($start, $end), 'jumlah' => $total, 'ditampilkan' => $rows->count(), 'transaksi' => $rows->values()];
    }

    private function saleDetail(string $number): array
    {
        $number = strtoupper(trim(ltrim($number, '#')));
        if ($number === '') {
            return ['error' => 'Nomor transaksi kosong. Minta pengguna menyebut nomornya, mis. TRX-081226-001.'];
        }

        $sale = Sale::with(['items', 'payments', 'user:id,name'])->where('invoice_no', $number)->first();
        if (! $sale) {
            return ['error' => "Transaksi {$number} tidak ditemukan."];
        }

        return [
            'nomor' => $sale->invoice_no,
            'waktu' => $this->localTime($sale->created_at),
            'pelanggan' => $sale->customer_name ?: Sale::GENERAL_CUSTOMER,
            'kasir' => $sale->user?->name,
            'status' => self::SALE_STATUS[$sale->payment_status] ?? $sale->payment_status,
            'metode' => Sale::METHOD_LABELS[$sale->payment_method] ?? $sale->payment_method,
            'total' => (int) $sale->total,
            'dibayar' => (int) $sale->paid_amount,
            'sisa' => $sale->isCancelled() ? 0 : $sale->remaining(),
            'barang' => $sale->items->map(fn ($i) => ['nama' => $i->product_name, 'jumlah' => (int) $i->qty, 'satuan' => $i->unit, 'harga' => (int) $i->unit_price, 'subtotal' => (int) $i->subtotal])->values(),
            'pembayaran' => $sale->payments->map(fn ($p) => ['tanggal' => $this->localTime($p->paid_at ?? $p->created_at), 'metode' => Sale::METHOD_LABELS[$p->method] ?? $p->method, 'jumlah' => (int) $p->amount])->values(),
            ...($sale->isCancelled() ? ['alasan_batal' => $sale->cancel_reason] : []),
        ];
    }

    // ── pelanggan ────────────────────────────────────────────────────────────

    private function customers(string $keyword): array
    {
        $query = DB::table('customers as c')
            ->leftJoin('sales as s', fn ($j) => $j->on('s.customer_id', '=', 'c.id')->where('s.payment_status', '<>', 'batal'))
            ->when($this->like($keyword), fn ($q, $like) => $q->where('c.name', 'ilike', $like))
            ->groupBy('c.id', 'c.name')
            ->selectRaw("c.name, count(s.id) as transaksi, coalesce(sum(s.total), 0) as belanja,
                coalesce(sum(s.total - s.paid_amount) filter (where s.payment_status = 'belum_lunas'), 0) as sisa");

        $total = DB::table('customers')->when($this->like($keyword), fn ($q, $like) => $q->where('name', 'ilike', $like))->count();
        $rows = $query->orderBy('c.name')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($c) => ['nama' => $c->name, 'jumlah_transaksi' => (int) $c->transaksi, 'total_belanja' => (int) $c->belanja, 'sisa_tagihan' => (int) $c->sisa]);

        return ['jumlah_pelanggan' => $total, 'ditampilkan' => $rows->count(), 'pelanggan' => $rows->values()];
    }

    private function receivables(string $customer): array
    {
        $rows = DB::table('sales')
            ->where('payment_status', 'belum_lunas')
            ->when($this->like($customer), fn ($q, $like) => $q->where('customer_name', 'ilike', $like))
            ->groupBy('customer_name')
            ->selectRaw('customer_name, count(*) as transaksi, sum(total - paid_amount) as sisa, min(created_at) as tertua')
            ->orderByDesc('sisa')->get();

        return [
            'jumlah_pelanggan' => $rows->count(),
            'total_sisa_tagihan' => (int) $rows->sum('sisa'),
            'pelanggan' => $rows->take(self::LIST_LIMIT)->map(fn ($r) => [
                'nama' => $r->customer_name ?: Sale::GENERAL_CUSTOMER,
                'jumlah_transaksi' => (int) $r->transaksi,
                'sisa_tagihan' => (int) $r->sisa,
                'transaksi_tertua' => substr((string) $this->localTime($r->tertua), 0, 10),
            ])->values(),
        ];
    }

    // ── keuangan ─────────────────────────────────────────────────────────────

    private function financeReport(array $a): array
    {
        [$start, $end] = $this->range($a);
        $report = $this->finance->rangeReport($start, $end);
        $s = $report['summary'];
        $pick = fn (string $k) => (int) ($s[$k] ?? 0);

        return [
            'periode' => $this->period($start, $end),
            'laba_rugi' => [
                'penjualan' => $pick('penjualan'),
                'hpp' => $pick('hpp'),
                'laba_kotor' => $pick('laba_kotor'),
                'biaya_operasional' => $pick('biaya_operasional'),
                'laba_usaha' => $pick('laba_usaha'),
                'jumlah_transaksi' => $pick('jumlah_transaksi'),
            ],
            'arus_kas' => [
                'kas_masuk' => $pick('kas_masuk'),
                'masuk_dari_penjualan' => $pick('masuk_penjualan'),
                'masuk_modal' => $pick('masuk_modal'),
                'masuk_lainnya' => $pick('masuk_lainnya'),
                'kas_keluar' => $pick('kas_keluar'),
                'bayar_pemasok' => $pick('bayar_pemasok'),
                'biaya_operasional' => $pick('biaya_operasional'),
                'prive' => $pick('prive'),
                'keluar_lainnya' => $pick('keluar_lainnya'),
                'arus_kas_bersih' => $pick('arus_kas_bersih'),
                'saldo_awal' => $pick('saldo_awal'),
                'saldo_akhir' => $pick('saldo_akhir'),
            ],
            'piutang_pelanggan' => $pick('piutang'),
            'pengeluaran_per_kategori' => collect($report['charts']['expense_by_category'] ?? [])
                ->map(fn ($c) => ['kategori' => $c['category'], 'jumlah' => (int) $c['amount']])->values(),
            'catatan' => 'Laba memakai basis akrual (nota yang dibuat di periode ini). Arus kas memakai uang yang benar-benar masuk/keluar.',
        ];
    }

    private function cashEntries(array $a): array
    {
        [$start, $end] = $this->range($a);
        $direction = in_array($a['arah'] ?? null, ['masuk', 'keluar'], true) ? $a['arah'] : null;
        $rows = $this->finance->entries($start, $end, $direction);

        return [
            'periode' => $this->period($start, $end),
            'jumlah' => $rows->count(),
            'total_masuk' => (int) $rows->where('type', 'masuk')->sum('amount'),
            'total_keluar' => (int) $rows->where('type', 'keluar')->sum('amount'),
            'catatan' => $rows->take(self::LIST_LIMIT)->map(fn ($e) => [
                'tanggal' => $e['date'] ?? null,
                'arah' => $e['type'] ?? null,
                'kategori' => $e['category'] ?? null,
                'subkategori' => $e['subcategory'] ?? null,
                'jumlah' => (int) ($e['amount'] ?? 0),
                'metode' => $e['method'] ?? null,
                'keterangan' => $e['description'] ?? null,
                'referensi' => $e['reference'] ?? null,
                'pelanggan' => $e['customer_name'] ?? null,
            ])->values(),
        ];
    }

    // ── pembelian & pemasok ──────────────────────────────────────────────────

    private function purchaseRow(Purchase $p): array
    {
        return [
            'nomor' => $p->purchase_no,
            'tanggal' => substr((string) $p->purchase_date, 0, 10),
            'jatuh_tempo' => $p->due_date ? substr((string) $p->due_date, 0, 10) : null,
            'pemasok' => $p->supplier?->name,
            'total' => (int) $p->total,
            'dibayar' => $p->paid(),
            'sisa_utang' => $p->debt(),
            'status_bayar' => $p->isCancelled() ? 'Dibatalkan' : (self::PURCHASE_PAYMENT[$p->paymentStatus()] ?? $p->paymentStatus()),
            'status_barang' => self::RECEIPT_STATUS[$p->status] ?? $p->status,
        ];
    }

    private function purchases(array $a): array
    {
        [$start, $end] = $this->range($a);
        $query = Purchase::with(['supplier:id,name', 'payments:id,purchase_id,amount'])
            ->whereBetween('purchase_date', [$start->toDateString(), $end->toDateString()])
            ->when($this->like((string) ($a['pemasok'] ?? '')), fn ($q, $like) => $q->whereHas('supplier', fn ($s) => $s->where('name', 'ilike', $like)));

        $all = $query->orderByDesc('purchase_date')->orderByDesc('id')->get();
        $active = $all->reject(fn (Purchase $p) => $p->isCancelled());

        return [
            'periode' => $this->period($start, $end),
            'jumlah_faktur' => $all->count(),
            'total_pembelian' => (int) $active->sum('total'),
            'total_dibayar' => (int) $active->sum(fn (Purchase $p) => $p->paid()),
            'total_sisa_utang' => (int) $active->sum(fn (Purchase $p) => $p->debt()),
            'catatan' => 'Faktur dibatalkan tidak dihitung di total.',
            'faktur' => $all->take(self::LIST_LIMIT)->map(fn (Purchase $p) => $this->purchaseRow($p))->values(),
        ];
    }

    private function supplierDebts(): array
    {
        $open = Purchase::with(['supplier:id,name', 'payments:id,purchase_id,amount'])->whereNull('cancelled_at')->get()
            ->filter(fn (Purchase $p) => $p->debt() > 0);

        $bySupplier = $open->groupBy(fn (Purchase $p) => $p->supplier?->name ?? '-')
            ->map(fn ($rows, $name) => [
                'pemasok' => $name,
                'jumlah_faktur' => $rows->count(),
                'sisa_utang' => (int) $rows->sum(fn (Purchase $p) => $p->debt()),
                'jatuh_tempo_terdekat' => $rows->pluck('due_date')->filter()->map(fn ($d) => substr((string) $d, 0, 10))->sort()->first(),
            ])->sortByDesc('sisa_utang')->values();

        return ['total_sisa_utang' => (int) $bySupplier->sum('sisa_utang'), 'pemasok' => $bySupplier->take(self::LIST_LIMIT)->values()];
    }

    private function suppliers(string $keyword): array
    {
        $suppliers = DB::table('suppliers')->when($this->like($keyword), fn ($q, $like) => $q->where('name', 'ilike', $like))->orderBy('name')->get(['id', 'name']);
        $purchases = Purchase::with('payments:id,purchase_id,amount')->whereIn('supplier_id', $suppliers->pluck('id'))->whereNull('cancelled_at')->get()->groupBy('supplier_id');

        return [
            'jumlah_pemasok' => $suppliers->count(),
            'pemasok' => $suppliers->take(self::LIST_LIMIT)->map(function ($s) use ($purchases) {
                $rows = $purchases->get($s->id, collect());

                return [
                    'nama' => $s->name,
                    'jumlah_faktur' => $rows->count(),
                    'total_pembelian' => (int) $rows->sum('total'),
                    'sisa_utang' => (int) $rows->sum(fn (Purchase $p) => $p->debt()),
                ];
            })->values(),
        ];
    }

    // ── karyawan & log ───────────────────────────────────────────────────────

    private function employees(): array
    {
        // Sengaja tanpa email, password, 2FA, dan percobaan login
        $rows = DB::table('users')->orderBy('role')->orderBy('name')
            ->get(['name', 'role', 'is_active', 'pending_approval', 'last_login_at'])
            ->map(fn ($u) => [
                'nama' => $u->name,
                'peran' => $u->role,
                'status' => $u->pending_approval ? 'Menunggu persetujuan' : ($u->is_active ? 'Aktif' : 'Nonaktif'),
                'terakhir_login' => $this->localTime($u->last_login_at),
            ]);

        return ['jumlah' => $rows->count(), 'karyawan' => $rows->values()];
    }

    private function activityLog(array $a): array
    {
        [$start, $end] = $this->range($a);
        $query = DB::table('activity_logs')
            ->whereRaw(Sale::localDateSql('created_at').' between ? and ?', [$start->toDateString(), $end->toDateString()])
            ->when($this->like((string) ($a['karyawan'] ?? '')), fn ($q, $like) => $q->where('user_name', 'ilike', $like));

        $total = (clone $query)->count();
        // Sengaja tanpa IP dan user agent
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIST_LIMIT)
            ->get(['created_at', 'user_name', 'user_role', 'module', 'action', 'description'])
            ->map(fn ($l) => ['waktu' => $this->localTime($l->created_at), 'nama' => $l->user_name, 'peran' => $l->user_role, 'modul' => $l->module, 'aksi' => $l->action, 'keterangan' => $l->description]);

        return ['periode' => $this->period($start, $end), 'jumlah' => $total, 'ditampilkan' => $rows->count(), 'aktivitas' => $rows->values()];
    }
}
