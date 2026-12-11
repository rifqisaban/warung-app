import { useSyncExternalStore } from "react";
import { api } from "../api";
import { UNKNOWN_REPLY } from "../utils/chatbotReplies";

/**
 * Status chatbot yang hidup di LUAR komponen halaman, supaya percakapan tidak hilang saat pindah
 * halaman (widget ikut dirender ulang di setiap halaman lewat DashboardLayout).
 *
 * - Percakapan + tampilan (bulat / popup / panel) disimpan di sessionStorage: bertahan saat pindah
 *   halaman dan refresh, hilang saat tab ditutup. Terikat ke user: ganti akun = percakapan baru.
 * - Posisi jendela yang digeser hanya berlaku selama jendela terbuka: saat di-minimize atau ditutup,
 *   chatbot kembali ke tombol bulat di pojok kanan bawah, dan jendela berikutnya terbuka di pojok itu lagi.
 * - clearChatbot() dipanggil saat logout.
 */

const SESSION_KEY = "warung.chatbot";
export const DEFAULT_POS = { x: 24, y: 24 }; // jarak (px) sudut kanan-bawah jendela dari kanan & bawah layar

/** Server menolak riwayat lebih dari 600 huruf per pesan (ChatbotController). */
const HISTORY_MAX_CHARS = 600;

export const GREETING_TEXT =
  "Halo! Saya asisten Warung. Tanyakan apa saja soal toko: stok, penjualan, barang terlaris, saran restok, tagihan, atau ringkasan hari ini (admin juga keuangan dan pembelian). Saya hanya bisa melihat data, tidak bisa mengubahnya.";

const greeting = () => ({ id: 0, from: "bot", text: GREETING_TEXT, at: Date.now() });
const fresh = (userId = null) => ({ userId, mode: "closed", messages: [greeting()], typing: false });

function loadSession() {
  try {
    const s = JSON.parse(sessionStorage.getItem(SESSION_KEY) ?? "null");
    if (s && Array.isArray(s.messages) && s.messages.length) return { ...fresh(s.userId), ...s, typing: false };
  } catch {
    /* data rusak: mulai baru */
  }
  return fresh();
}

let state = { ...loadSession(), pos: DEFAULT_POS };
const listeners = new Set();

function set(patch) {
  state = { ...state, ...patch };
  try {
    const { userId, mode, messages } = state;
    sessionStorage.setItem(SESSION_KEY, JSON.stringify({ userId, mode, messages }));
  } catch {
    /* penyimpanan browser tidak tersedia: percakapan hanya bertahan selama halaman terbuka */
  }
  listeners.forEach((l) => l());
}

export const chatbot = {
  subscribe(listener) {
    listeners.add(listener);
    return () => listeners.delete(listener);
  },
  get: () => state,

  /** Percakapan milik user lain (mis. ganti akun di tab yang sama) tidak boleh terlihat. */
  ensureUser(userId) {
    if (userId && state.userId !== userId) set({ ...fresh(userId) });
  },

  /** Minimize ("closed") mengembalikan jendela ke pojok kanan bawah; percakapan tetap. */
  setMode: (mode) => set(mode === "closed" ? { mode, pos: DEFAULT_POS } : { mode }),

  /** Tutup: percakapan dihapus, kembali ke tombol bulat di pojok kanan bawah. */
  reset: () => set({ ...fresh(state.userId), pos: DEFAULT_POS }),

  /** Posisi jendela setelah digeser (hanya selama jendela terbuka). */
  setPos: (pos) => set({ pos }),

  /**
   * Kirim pertanyaan. Jawaban tetap masuk walaupun pengguna sudah pindah halaman sebelum
   * server menjawab, karena state ada di luar komponen.
   */
  async send(value, { onDisabled } = {}) {
    const msg = value.trim();
    if (!msg || state.typing) return;

    // Beberapa pesan terakhir ikut dikirim supaya pertanyaan lanjutan ("siapa aja?") nyambung
    const history = state.messages.filter((m) => m.id !== 0).slice(-8)
      .map((m) => ({ role: m.from === "user" ? "user" : "assistant", text: m.text.slice(0, HISTORY_MAX_CHARS) }));
    set({ messages: [...state.messages, { id: Date.now(), from: "user", text: msg, at: Date.now() }], typing: true });

    let reply;
    try {
      const res = await api("/api/chatbot", { method: "POST", body: { message: msg, history } });
      reply = res.reply ?? UNKNOWN_REPLY;
    } catch (err) {
      if (err?.status === 403) {
        reply = "Chatbot sedang dimatikan oleh admin.";
        onDisabled?.();
      } else {
        reply = "Maaf, saya sedang tidak bisa mengambil data toko. Coba lagi sebentar lagi.";
      }
    }
    set({ messages: [...state.messages, { id: Date.now() + 1, from: "bot", text: reply, at: Date.now() }], typing: false });
  },
};

/** Dipanggil saat logout: percakapan berisi data toko tidak boleh tertinggal di browser. */
export function clearChatbot() {
  try {
    sessionStorage.removeItem(SESSION_KEY);
  } catch {
    /* abaikan */
  }
  state = { ...fresh(), pos: DEFAULT_POS };
  listeners.forEach((l) => l());
}

export function useChatbot() {
  return useSyncExternalStore(chatbot.subscribe, chatbot.get);
}
