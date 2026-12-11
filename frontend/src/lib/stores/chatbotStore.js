import { useSyncExternalStore } from "react";
import { api } from "../api";
import { UNKNOWN_REPLY } from "../utils/chatbotReplies";

/**
 * Status chatbot yang hidup di LUAR komponen halaman, supaya percakapan tidak hilang saat pindah
 * halaman (widget ikut dirender ulang di setiap halaman lewat DashboardLayout).
 *
 * - Percakapan + tampilan (bulat / popup / panel) disimpan di sessionStorage: bertahan saat pindah
 *   halaman dan refresh, hilang saat tab ditutup. Terikat ke user: ganti akun = percakapan baru.
 * - Posisi hasil digeser disimpan di localStorage: preferensi perangkat ini.
 * - clearChatbot() dipanggil saat logout.
 */

const SESSION_KEY = "warung.chatbot";
const POS_KEY = "warung.chatbotPos";
export const DEFAULT_POS = { x: 24, y: 24 }; // jarak (px) sudut kanan-bawah widget dari kanan & bawah layar

export const GREETING_TEXT =
  "Halo! Saya asisten Warung. Tanyakan stok barang, penjualan, transaksi, pelanggan dan tagihan, atau (khusus admin) keuangan, pembelian, dan pemasok. Saya hanya bisa melihat data, tidak bisa mengubahnya.";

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

function loadPos() {
  try {
    const p = JSON.parse(localStorage.getItem(POS_KEY) ?? "null");
    if (p && Number.isFinite(p.x) && Number.isFinite(p.y)) return { x: p.x, y: p.y };
  } catch {
    /* pakai posisi bawaan */
  }
  return DEFAULT_POS;
}

let state = { ...loadSession(), pos: loadPos() };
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

  setMode: (mode) => set({ mode }),

  /** Tutup: percakapan dihapus, kembali ke tombol bulat. */
  reset: () => set({ ...fresh(state.userId) }),

  setPos(pos) {
    set({ pos });
    try {
      localStorage.setItem(POS_KEY, JSON.stringify(pos));
    } catch {
      /* posisi hanya berlaku sampai halaman ditutup */
    }
  },

  /**
   * Kirim pertanyaan. Jawaban tetap masuk walaupun pengguna sudah pindah halaman sebelum
   * server menjawab, karena state ada di luar komponen.
   */
  async send(value, { onDisabled } = {}) {
    const msg = value.trim();
    if (!msg || state.typing) return;

    // Beberapa pesan terakhir ikut dikirim supaya pertanyaan lanjutan ("siapa aja?") nyambung
    const history = state.messages.filter((m) => m.id !== 0).slice(-8)
      .map((m) => ({ role: m.from === "user" ? "user" : "assistant", text: m.text }));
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
  state = { ...fresh(), pos: state.pos };
  listeners.forEach((l) => l());
}

export function useChatbot() {
  return useSyncExternalStore(chatbot.subscribe, chatbot.get);
}
