<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Saran restok dan ringkasan harian tanpa LLM. Dipakai sebagai cadangan kalau LLM tidak tersedia;
 * datanya dari StoreTools yang sama dengan yang dibaca LLM.
 *
 * reply() mengembalikan null kalau pertanyaannya bukan soal keduanya.
 */
class InsightChatbot
{
    private const SHOWN = 10;

    public function __construct(private StoreTools $tools) {}

    public function reply(string $message, bool $isAdmin): ?string
    {
        $text = Str::lower($message);

        if (preg_match('/(ringkasan|rangkuman|rekap hari ini)/', $text)) {
            return $this->daily($isAdmin);
        }

        if (preg_match('/(restok|restock|re-stok|kulakan|saran beli|(harus|perlu) (di)?beli)/', $text)) {
            return $this->restock();
        }

        return null;
    }

    private function restock(): string
    {
        $data = $this->tools->run('saran_restok', []);

        if ($data['jumlah_perlu_restok'] === 0) {
            return 'Belum ada barang yang perlu direstok. 👍';
        }

        $lines = collect($data['barang'])->take(self::SHOWN)->map(function (array $i) {
            $when = match (true) {
                $i['stok'] <= 0 => 'sudah habis',
                $i['perkiraan_hari_sampai_habis'] === null => 'sisa '.$i['stok'].' '.$i['satuan'],
                $i['perkiraan_hari_sampai_habis'] === 0 => 'sisa '.$i['stok'].' '.$i['satuan'].', bisa habis hari ini',
                default => 'sisa '.$i['stok'].' '.$i['satuan'].', habis dalam ±'.$i['perkiraan_hari_sampai_habis'].' hari',
            };

            return "- {$i['nama']}: {$when}. Saran beli {$i['saran_beli']} {$i['satuan']}.";
        })->implode("\n");
        $rest = $data['jumlah_perlu_restok'] - self::SHOWN;

        return "Ada {$data['jumlah_perlu_restok']} barang yang perlu direstok:\n{$lines}"
            .($rest > 0 ? "\n…dan {$rest} lainnya." : '')
            ."\n{$data['dasar_hitungan']}";
    }

    private function daily(bool $isAdmin): string
    {
        $d = $this->tools->run('ringkasan_harian', [], $isAdmin);
        $date = CarbonImmutable::parse($d['tanggal'])->locale('id')->isoFormat('D MMMM YYYY');

        $best = collect($d['barang_terlaris_hari_ini'])->map(fn ($b) => "{$b['nama']} ({$b['terjual']} {$b['satuan']})")->implode(', ');
        $restock = collect($d['perlu_restok']['teratas'])->map(fn ($i) => $i['nama'])->implode(', ');

        $lines = [
            "Ringkasan toko {$date}:",
            "- Penjualan: {$this->rupiah($d['penjualan_hari_ini']['total'])} dari {$d['penjualan_hari_ini']['jumlah_transaksi']} transaksi (kemarin {$this->rupiah($d['penjualan_kemarin']['total'])})",
            '- Terlaris: '.($best ?: 'belum ada penjualan'),
            "- Stok: {$d['stok']['habis']} habis, {$d['stok']['menipis']} menipis",
            '- Perlu restok: '.($d['perlu_restok']['jumlah'] > 0 ? "{$d['perlu_restok']['jumlah']} barang, antara lain {$restock}" : 'tidak ada'),
            "- Belum lunas: {$this->rupiah($d['tagihan_belum_lunas']['total'])} dari {$d['tagihan_belum_lunas']['jumlah_pelanggan']} pelanggan",
        ];

        if ($isAdmin) {
            $f = $d['keuangan_hari_ini'];
            $lines[] = "- Kas masuk {$this->rupiah($f['kas_masuk'])}, keluar {$this->rupiah($f['kas_keluar'])}, laba usaha {$this->rupiah($f['laba_usaha'])}";
        }

        return implode("\n", $lines);
    }

    private function rupiah(int $n): string
    {
        return ($n < 0 ? '-' : '').'Rp'.number_format(abs($n), 0, ',', '.');
    }
}
