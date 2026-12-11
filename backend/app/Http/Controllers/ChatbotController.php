<?php

namespace App\Http\Controllers;

use App\Models\StoreProfile;
use App\Services\GroqChat;
use App\Services\InsightChatbot;
use App\Services\SalesChatbot;
use App\Services\StockChatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chatbot toko. Alur: pertanyaan -> LLM (Groq) memanggil alat -> Laravel membaca database -> LLM menyusun jawaban.
 *
 * Chatbot HANYA MELIHAT data: semua alat (ChatTools) cuma membaca dan dibatasi sesuai peran
 * (kasir sama dengan menu yang bisa ia buka, admin semua). Nama pelanggan dikirim ke Groq sebagai kode
 * (CustomerAlias), tanpa password, 2FA, email login, nomor HP, alamat, atau IP.
 *
 * Kalau Groq belum diatur atau gagal, jawabannya datang dari aturan kata kunci
 * (InsightChatbot untuk saran restok & ringkasan harian, SalesChatbot, StockChatbot). reply null = tidak dikenali.
 */
class ChatbotController extends Controller
{
    /** Saat memakai aturan kata kunci, topik ini dijawab SalesChatbot, selain itu StockChatbot. */
    private const SALES_TOPICS = '/(tagihan|utang|hutang|tunggak|penjualan|omzet|pendapatan|pelanggan|lunas|transaksi)/u';

    public function ask(Request $request, StockChatbot $rules, SalesChatbot $sales, InsightChatbot $insight, GroqChat $llm): JsonResponse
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

        $bot = preg_match(self::SALES_TOPICS, mb_strtolower($data['message'])) ? $sales : $rules;

        $reply = $insight->reply($data['message'], $request->user()->role === 'admin') ?? $bot->reply($data['message']);

        return response()->json(['reply' => $reply, 'source' => 'rules']);
    }
}
