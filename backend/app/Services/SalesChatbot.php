<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chatbot tagihan dan penjualan dengan aturan kata kunci. Dipakai sebagai cadangan kalau LLM tidak tersedia.
 * Transaksi batal tidak dihitung. Tanggal mengikuti waktu toko (WIB).
 *
 * reply() mengembalikan null kalau pertanyaannya tidak dikenali.
 */
class SalesChatbot
{
    private const LIST_LIMIT = 15;

    public function reply(string $message): ?string
    {
        $text = Str::lower(trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $message))));

        if (preg_match('/(belum|utang|hutang|tagihan|tunggak)/', $text)) {
            return $this->unpaid($text);
        }

        if (preg_match('/(penjualan|omzet|pendapatan|transaksi)/', $text)) {
            return $this->sales($text);
        }

        if (preg_match('/(berapa|jumlah|total).*pelanggan|pelanggan.*(berapa|jumlah)/', $text)) {
            return 'Saat ini ada '.Customer::count().' pelanggan terdaftar.';
        }

        return null;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(Sale::TIMEZONE);
    }

    private function unpaid(string $text): string
    {
        $date = match (true) {
            str_contains($text, 'kemarin') => $this->today()->subDay(),
            str_contains($text, 'hari ini') => $this->today(),
            default => null,
        };
        $label = $date ? (str_contains($text, 'kemarin') ? ' kemarin' : ' hari ini') : '';

        $rows = DB::table('sales')
            ->join('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sales.payment_status', 'belum_lunas')
            ->when($date, fn ($q) => $q->whereRaw(Sale::localDateSql('sales.created_at').' = ?', [$date->toDateString()]))
            ->groupBy('customers.id', 'customers.name')
            ->selectRaw('customers.name, count(*) as transaksi, sum(sales.total - sales.paid_amount) as sisa')
            ->orderByDesc('sisa')
            ->orderBy('customers.name')
            ->get();

        if ($rows->isEmpty()) {
            return 'Tidak ada pelanggan yang memiliki tagihan belum lunas'.$label.'. 🎉';
        }

        $lines = $rows->take(self::LIST_LIMIT)->map(
            fn ($r) => "- {$r->name} ({$this->rupiah($r->sisa)}, {$r->transaksi} transaksi)"
        )->implode("\n");
        $rest = $rows->count() - self::LIST_LIMIT;

        return "Ada {$rows->count()} pelanggan yang belum membayar lunas{$label}, total sisa tagihan {$this->rupiah($rows->sum('sisa'))}. Daftarnya:\n"
            .$lines
            .($rest > 0 ? "\n…dan {$rest} lainnya. Lihat selengkapnya di menu Daftar Pelanggan." : '');
    }

    private function sales(string $text): string
    {
        $period = $this->period($text);
        if (! $period) {
            return 'Saya belum bisa menghitung periode itu. Coba: hari ini, kemarin, 7 hari terakhir, bulan ini, atau bulan lalu.';
        }
        [$from, $to, $label] = $period;

        $localDate = Sale::localDateSql('sales.created_at');
        $row = DB::table('sales')
            ->where('payment_status', '<>', 'batal')
            ->whereRaw("{$localDate} >= ?", [$from->toDateString()])
            ->whereRaw("{$localDate} <= ?", [$to->toDateString()])
            ->selectRaw('coalesce(sum(total), 0) as total, count(*) as jumlah')
            ->first();

        return "Penjualan bersih {$label} {$this->rupiah($row->total)} dari {$row->jumlah} transaksi.";
    }

    /**
     * Periode yang disebut di pertanyaan. Tanpa keterangan waktu = hari ini; keterangan waktu yang
     * tidak dikenali = null, supaya tidak menjawab dengan angka periode yang salah.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}|null
     */
    private function period(string $text): ?array
    {
        $today = $this->today();
        $lastDays = fn (int $n) => [$today->subDays($n - 1), $today, "{$n} hari terakhir"];

        if (preg_match('/(\d{1,3}) hari/', $text, $m) && (int) $m[1] > 0) {
            return $lastDays((int) $m[1]);
        }

        return match (true) {
            str_contains($text, 'kemarin') => [$today->subDay(), $today->subDay(), 'kemarin'],
            (bool) preg_match('/(seminggu|sepekan|minggu terakhir)/', $text) => $lastDays(7),
            str_contains($text, 'minggu ini') => [$today->startOfWeek(), $today, 'minggu ini'],
            str_contains($text, 'bulan lalu') => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth(), 'bulan lalu'],
            str_contains($text, 'bulan ini') => [$today->startOfMonth(), $today, 'bulan ini'],
            (bool) preg_match('/(minggu|pekan|bulan|tahun|tanggal|januari|februari|maret|april|\bmei\b|juni|juli|agustus|september|oktober|november|desember)/', $text) => null,
            default => [$today, $today, 'hari ini'],
        };
    }

    private function rupiah(int|string|float $n): string
    {
        return 'Rp'.number_format((int) $n, 0, ',', '.');
    }
}
