import { useEffect, useRef, useState } from "react";
import { GripHorizontal, Maximize2, Minimize2, Minus, Send, Sparkles, X } from "lucide-react";
import { Button } from "../ui";
import { cn } from "../../utils/cn";
import { formatJam, isChatbotEnabled, refreshStoreProfile, STORE_PROFILE_EVENT } from "../../utils/pos";
import { QUICK_PROMPTS } from "../../utils/chatbotReplies";
import { chatbot, useChatbot } from "../../stores/chatbotStore";
import { useAuth } from "../../stores/AuthContext";

const FAB = 56; // diameter tombol bulat
const POPUP_W = 380;
const POPUP_H = 520;
const MARGIN = 8; // jarak minimum dari tepi layar

const clamp = (v, min, max) => Math.min(Math.max(v, min), Math.max(min, max));

function useViewport() {
  const [vp, setVp] = useState(() => ({ w: window.innerWidth, h: window.innerHeight }));
  useEffect(() => {
    const h = () => setVp({ w: window.innerWidth, h: window.innerHeight });
    window.addEventListener("resize", h);
    return () => window.removeEventListener("resize", h);
  }, []);
  return vp;
}

/**
 * Geser elemen dengan mouse / sentuh. pos = jarak sudut kanan-bawah elemen dari kanan & bawah layar.
 * Gerakan < 5 px dianggap klik biasa (tombol bulat tetap bisa diklik untuk membuka).
 */
function useDrag(shownPos, size, viewport) {
  const drag = useRef(null);
  const moved = useRef(false); // true sesaat setelah digeser, supaya klik penutup gerakan diabaikan
  const [live, setLive] = useState(null);

  const fit = (p) => ({
    x: clamp(p.x, MARGIN, viewport.w - size.w - MARGIN),
    y: clamp(p.y, MARGIN, viewport.h - size.h - MARGIN),
  });

  const handlers = {
    onPointerDown(e) {
      if (e.button !== 0 || e.target.closest("[data-no-drag]")) return;
      drag.current = { sx: e.clientX, sy: e.clientY, start: shownPos, moved: false, last: shownPos };
      moved.current = false;
      e.currentTarget.setPointerCapture?.(e.pointerId);
    },
    onPointerMove(e) {
      const d = drag.current;
      if (!d) return;
      const dx = e.clientX - d.sx;
      const dy = e.clientY - d.sy;
      if (!d.moved && Math.hypot(dx, dy) < 5) return;
      d.moved = true;
      d.last = fit({ x: d.start.x - dx, y: d.start.y - dy });
      setLive(d.last);
    },
    onPointerUp() {
      const d = drag.current;
      drag.current = null;
      if (d?.moved) {
        moved.current = true;
        chatbot.setPos(d.last);
      }
      setLive(null);
    },
  };
  handlers.onPointerCancel = handlers.onPointerUp;

  return { pos: live ?? fit(shownPos), handlers, wasDragged: () => { const m = moved.current; moved.current = false; return m; } };
}

/**
 * Asisten chatbot di semua halaman admin.
 * mode: "closed" (tombol bulat) | "popup" (jendela ringkas, bisa digeser) | "drawer" (panel samping penuh).
 * Percakapan & tampilan disimpan di chatbotStore, jadi tidak hilang saat pindah halaman.
 * Disembunyikan bila admin mematikan chatbot di Pengaturan Profil Toko.
 */
export default function ChatbotWidget() {
  const { user } = useAuth();
  const { mode, messages, typing, pos } = useChatbot();
  const [enabled, setEnabled] = useState(isChatbotEnabled);
  const [text, setText] = useState("");
  const endRef = useRef(null);
  const viewport = useViewport();

  const popupSize = { w: Math.min(POPUP_W, viewport.w - 2 * MARGIN), h: Math.min(POPUP_H, viewport.h - 2 * MARGIN) };
  const fabDrag = useDrag(pos, { w: FAB, h: FAB }, viewport);
  const popupDrag = useDrag(pos, popupSize, viewport);

  useEffect(() => { chatbot.ensureUser(user?.id); }, [user?.id]);

  // Saklar chatbot berubah (admin menyimpan profil, atau tab lain) tanpa perlu reload
  useEffect(() => {
    const onProfile = (e) => setEnabled(e.detail?.chatbotEnabled !== false);
    const onStorage = () => setEnabled(isChatbotEnabled());
    window.addEventListener(STORE_PROFILE_EVENT, onProfile);
    window.addEventListener("storage", onStorage);
    return () => {
      window.removeEventListener(STORE_PROFILE_EVENT, onProfile);
      window.removeEventListener("storage", onStorage);
    };
  }, []);

  useEffect(() => { endRef.current?.scrollIntoView({ behavior: "smooth" }); }, [messages, typing, mode]);
  useEffect(() => {
    if (mode === "closed") return undefined;
    const h = (e) => e.key === "Escape" && chatbot.setMode("closed");
    document.addEventListener("keydown", h);
    return () => document.removeEventListener("keydown", h);
  }, [mode]);

  if (!enabled) return null;

  const send = (value) => {
    setText("");
    chatbot.send(value, { onDisabled: () => refreshStoreProfile().catch(() => {}) });
  };

  if (mode === "closed") {
    return (
      <button
        type="button" aria-label="Buka chatbot (bisa digeser)" title="Buka chatbot · seret untuk memindahkan"
        {...fabDrag.handlers}
        onClick={() => { if (!fabDrag.wasDragged()) chatbot.setMode("popup"); }}
        style={{ right: fabDrag.pos.x, bottom: fabDrag.pos.y, width: FAB, height: FAB }}
        className="fixed z-40 flex cursor-grab touch-none select-none items-center justify-center rounded-full bg-brand-600 text-white shadow-lg transition-colors hover:bg-brand-700 focus:outline-none focus-visible:ring-4 focus-visible:ring-brand-600/40 active:cursor-grabbing"
      >
        <Sparkles className="h-6 w-6" aria-hidden />
      </button>
    );
  }

  const drawer = mode === "drawer";
  const iconBtn = "flex h-8 w-8 items-center justify-center rounded-full bg-white/15 hover:bg-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60";

  return (
    <section
      role="dialog" aria-label="Chatbot"
      style={drawer ? undefined : { right: popupDrag.pos.x, bottom: popupDrag.pos.y, width: popupSize.w, height: popupSize.h }}
      className={drawer
        ? "fixed right-0 top-0 z-40 flex h-full w-full max-w-[420px] flex-col border-l border-neutral-100 bg-white shadow-xl"
        : "fixed z-40 flex flex-col overflow-hidden rounded-2xl border border-neutral-100 bg-white shadow-xl"}
    >
      <header
        {...(drawer ? {} : popupDrag.handlers)}
        className={cn("flex items-center justify-between bg-brand-600 px-5 py-4 text-white", !drawer && "cursor-grab touch-none select-none active:cursor-grabbing")}
        title={drawer ? undefined : "Seret untuk memindahkan"}
      >
        <div className="flex items-center gap-2">
          {!drawer && <GripHorizontal className="h-4 w-4 text-white/60" aria-hidden />}
          <div><h2 className="text-lg font-bold leading-tight">ChatBot</h2><p className="text-xs text-white/80">Asisten toko · hanya melihat data</p></div>
        </div>
        <div className="flex gap-1.5" data-no-drag>
          <button type="button" onClick={() => chatbot.setMode(drawer ? "popup" : "drawer")} aria-label={drawer ? "Kecilkan ke jendela" : "Perbesar ke panel samping"} title={drawer ? "Kecilkan ke jendela" : "Perbesar"} className={iconBtn}>
            {drawer ? <Minimize2 className="h-4 w-4" aria-hidden /> : <Maximize2 className="h-4 w-4" aria-hidden />}
          </button>
          <button type="button" onClick={() => chatbot.setMode("closed")} aria-label="Minimize ke tombol bulat (percakapan tetap tersimpan)" title="Minimize (percakapan tetap tersimpan)" className={iconBtn}>
            <Minus className="h-4 w-4" aria-hidden />
          </button>
          <button type="button" onClick={() => chatbot.reset()} aria-label="Tutup dan hapus percakapan" title="Tutup & hapus percakapan" className={iconBtn}>
            <X className="h-4 w-4" aria-hidden />
          </button>
        </div>
      </header>

      <div className="scrollbar-thin flex-1 space-y-3 overflow-y-auto bg-neutral-50 p-4" aria-live="polite">
        {messages.map((m) => (
          <div key={m.id} className={cn("flex items-end gap-2", m.from === "user" && "justify-end")}>
            {m.from === "bot" && <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600"><Sparkles className="h-4 w-4" aria-hidden /></span>}
            <div className={cn("max-w-[80%] whitespace-pre-line rounded-2xl border px-4 py-2.5 text-sm text-neutral-900", m.from === "user" ? "border-neutral-100 bg-white" : "border-transparent bg-brand-50")}>
              {m.text}
              <p className="mt-1 text-[10px] text-neutral-500">{formatJam(new Date(m.at))}</p>
            </div>
          </div>
        ))}
        {typing && <p className="pl-10 text-xs text-neutral-500">Mengetik…</p>}
        {messages.length === 1 && (
          <div className="flex flex-wrap gap-2 pl-10">
            {QUICK_PROMPTS.map((p) => (
              <button key={p} type="button" onClick={() => send(p)} className="rounded-full border border-brand-600/30 bg-white px-3 py-1.5 text-xs font-medium text-brand-700 hover:bg-brand-50">{p}</button>
            ))}
          </div>
        )}
        <div ref={endRef} />
      </div>

      <form onSubmit={(e) => { e.preventDefault(); send(text); }} className="flex items-center gap-2 border-t border-neutral-100 bg-white p-3">
        <input value={text} onChange={(e) => setText(e.target.value)} placeholder="Tulis pesan untuk chatbot..." aria-label="Pesan"
          className="h-11 min-w-0 flex-1 rounded-lg border border-neutral-200 px-3 text-sm placeholder:text-neutral-400 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15" />
        <Button type="submit" fullWidth={false} disabled={!text.trim() || typing} aria-label="Kirim"><Send className="h-4 w-4" aria-hidden /></Button>
      </form>
    </section>
  );
}
