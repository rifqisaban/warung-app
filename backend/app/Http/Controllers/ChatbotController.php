<?php

namespace App\Http\Controllers;

use App\Services\GroqChat;
use App\Services\InsightChatbot;
use App\Services\SalesChatbot;
use App\Services\StockChatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chatbot toko. Alur: pertanyaan -> LLM (Groq) memanggil alat -> Laravel membaca database -> LLM menyusun jawaban.
 * Kalau Groq belum diatur atau gagal, jawabannya datang dari aturan kata kunci (InsightChatbot, SalesChatbot, StockChatbot).
 * reply null = tidak dikenali.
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

        if ($llm->configured()) {
            $history = collect($data['history'] ?? [])->map(fn ($m) => ['role' => $m['role'], 'content' => $m['text']])->all();

            if (($answer = $llm->reply($data['message'], $request->user(), $history)) !== null) {
                return response()->json(['reply' => $answer, 'source' => 'llm']);
            }
        }

        $bot = preg_match(self::SALES_TOPICS, mb_strtolower($data['message'])) ? $sales : $rules;

        $reply = $insight->reply($data['message'], $request->user()->role === 'admin') ?? $bot->reply($data['message']);

        return response()->json(['reply' => $reply, 'source' => 'rules']);
    }
}
