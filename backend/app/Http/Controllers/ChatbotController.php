<?php

namespace App\Http\Controllers;

use App\Models\StoreProfile;
use App\Services\GroqChat;
use App\Services\SalesChatbot;
use App\Services\StockChatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chatbot toko. Alur: pertanyaan -> LLM (Groq) memanggil alat -> Laravel membaca database -> LLM menyusun jawaban.
 *
 * Chatbot HANYA MELIHAT data: semua alat (ChatTools) cuma membaca dan dibatasi sesuai peran
 * (kasir sama dengan menu yang bisa ia buka, admin semua). Data yang dikirim ke Groq hanya hasil alat
 * yang diminta, tanpa password, 2FA, email login, nomor HP, alamat, atau IP.
 *
 * Cadangan kalau Groq belum diatur atau gagal: aturan kata kunci dari database
 * (SalesChatbot untuk tagihan/penjualan/pelanggan, StockChatbot untuk stok). reply null = tidak dikenali.
 */
class ChatbotController extends Controller
{
    /** Topik yang dijawab SalesChatbot saat Groq tidak bisa dipakai. */
    private const SALES_TOPICS = '/\b(tagihan|utang|hutang|tunggak\w*|penjualan|omzet|pendapatan|pelanggan|lunas|transaksi|keuangan|laba|untung)\b/u';

    public function ask(Request $request, StockChatbot $rules, SalesChatbot $sales, GroqChat $llm): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:300'],
            'history' => ['sometimes', 'array', 'max:10'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.text' => ['required', 'string', 'max:600'],
        ]);

        // Hanya membaca, jadi tidak dimasukkan ke Log Karyawan (setiap pesan akan memenuhi log)
        $request->attributes->set('activity_logged', true);

        // Admin bisa mematikan chatbot di Pengaturan Profil Toko: berlaku untuk semua akun
        abort_unless(StoreProfile::current()->chatbotEnabled(), 403, 'Chatbot sedang dimatikan oleh admin.');

        if ($llm->configured()) {
            $history = collect($data['history'] ?? [])->map(fn ($m) => ['role' => $m['role'], 'content' => $m['text']])->all();

            if (($answer = $llm->reply($request->user(), $data['message'], $history)) !== null) {
                return response()->json(['reply' => $answer, 'source' => 'llm']);
            }
        }

        $reply = preg_match(self::SALES_TOPICS, mb_strtolower($data['message']))
            ? $sales->reply($data['message'])
            : null;

        return response()->json(['reply' => $reply ?? $rules->reply($data['message']), 'source' => 'rules']);
    }
}
