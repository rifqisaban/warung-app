<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Collection;

/**
 * Nama pelanggan tidak dikirim ke LLM: diganti kode [PLG<id>] sebelum keluar dari server,
 * lalu dikembalikan menjadi nama asli sebelum ditampilkan ke pengguna.
 */
class CustomerAlias
{
    private ?Collection $names = null;

    /** id => nama, nama terpanjang dulu supaya "Budi Santoso" tidak tertimpa "Budi". */
    private function names(): Collection
    {
        return $this->names ??= Customer::query()->pluck('name', 'id')->sortByDesc(fn (string $n) => mb_strlen($n));
    }

    public function code(int $id): string
    {
        return "[PLG{$id}]";
    }

    /** Ganti nama lengkap pelanggan di dalam teks dengan kodenya. */
    public function mask(string $text): string
    {
        foreach ($this->names() as $id => $name) {
            if (mb_strlen($name) >= 3) {
                $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', $this->code($id), $text);
            }
        }

        return $text;
    }

    /** Kembalikan kode menjadi nama. LLM kadang menulisnya tanpa kurung siku. */
    public function unmask(string $text): string
    {
        return preg_replace_callback(
            '/\[?\bPLG(\d+)\b\]?/',
            fn (array $m) => $this->names()->get((int) $m[1], 'pelanggan'),
            $text,
        );
    }
}
