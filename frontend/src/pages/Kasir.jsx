import { useEffect, useMemo, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { CalendarDays, LayoutGrid, List, Search } from "lucide-react";
import { GENERAL_CUSTOMER } from "../lib/data/posMockData";
import { formatTanggal, getInvoiceSize, getProductView, printDoc, setInvoiceSize, setProductView } from "../lib/utils/pos";
import { cn } from "../lib/utils/cn";
import { useStock } from "../lib/stores/StockContext";
import { createSale, fetchNextSaleNo } from "../lib/utils/sales";
import AdminShell from "../lib/components/layout/AdminShell";
import { useCart } from "../lib/hooks/useCart";
import { useCatalog, useStockAdjust } from "../lib/hooks/useCatalog";
import ProductCard from "../lib/components/pos/ProductCard";
import CartPanel from "../lib/components/pos/CartPanel";
import CustomerPickerModal from "../lib/components/pos/CustomerPickerModal";
import PaymentSuccess from "../lib/components/pos/PaymentSuccess";

function KasirContent() {
  const navigate = useNavigate();
  const cart = useCart();
  const searchRef = useRef(null);
  const savingRef = useRef(false);
  const catalog = useCatalog();
  const { categories } = useStock();
  const adjustStock = useStockAdjust();
  const [category, setCategory] = useState("");
  // Tampilan daftar barang: kotak atau baris (diingat di komputer ini)
  const [view, setViewState] = useState(getProductView);
  const setView = (v) => { setViewState(v); setProductView(v); };
  const [trxNo, setTrxNo] = useState("");

  const [query, setQuery] = useState("");
  const [customer, setCustomer] = useState(GENERAL_CUSTOMER);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [method, setMethod] = useState("Tunai");
  const [cash, setCash] = useState(0);
  // Dokumen yang dicetak saat checkout: "receipt" (struk 58mm), "invoice" (faktur A4/A5), atau "none" (tanpa cetak)
  const [selectedPrintDoc, setSelectedPrintDoc] = useState("receipt");
  // Ukuran faktur diingat per komputer kasir
  const [printSize, setPrintSizeState] = useState(getInvoiceSize);
  const setPrintSize = (v) => {
    setPrintSizeState(v);
    setInvoiceSize(v);
  };
  const [error, setError] = useState("");
  const [done, setDone] = useState(null);

  const isGeneral = customer.id === GENERAL_CUSTOMER.id;
  const change = Math.max(cash - cart.total, 0);
  const remaining = Math.max(cart.total - cash, 0);

  useEffect(() => {
    const h = (e) => { if (e.key === "F2") { e.preventDefault(); searchRef.current?.focus(); } };
    window.addEventListener("keydown", h);
    return () => window.removeEventListener("keydown", h);
  }, []);

  const products = useMemo(() => {
    const q = query.trim().toLowerCase();
    return catalog.filter((p) => (!q || p.name.toLowerCase().includes(q)) && (!category || p.category === category));
  }, [query, category, catalog]);
  const inCart = useMemo(() => new Set(cart.items.map((i) => i.id)), [cart.items]);

  // Nomor transaksi berikutnya (perkiraan; nomor final ditetapkan server saat disimpan)
  useEffect(() => {
    if (done) return;
    fetchNextSaleNo().then(setTrxNo).catch(() => setTrxNo(""));
  }, [done]);

  // Simpan ke server: stok terpotong, pembayaran tercatat (otomatis masuk laporan keuangan)
  const finalize = async (cashValue) => {
    if (savingRef.current) return;
    savingRef.current = true;
    try {
      const tx = await createSale({ customer, method, cash: cashValue, items: cart.items, printDoc: selectedPrintDoc, printSize });
      adjustStock(Object.fromEntries(tx.items.map((i) => [i.id, -i.qty])));
      setDone(tx);
      // "Tanpa cetak": dialog cetak tidak dibuka (printDoc mengabaikan "none")
      if (tx.printDoc !== "none") setTimeout(() => printDoc(tx.printDoc, tx.printSize), 400);
    } catch (e) {
      setError(e.message);
    } finally {
      savingRef.current = false;
    }
  };

  const pay = () => {
    if (!cart.items.length) return;
    if (cash <= 0) return setError("Masukkan nominal uang yang diterima.");
    if (remaining > 0 && isGeneral) return setError("Uang kurang. Pilih pelanggan untuk mencatat sisa tagihan.");
    setError("");
    finalize(cash);
  };

  // "Simpan transaksi" = catat sebagai tagihan belum lunas (wajib pelanggan terdaftar)
  const save = () => {
    if (isGeneral) return setError("Pilih pelanggan untuk menyimpan transaksi belum lunas.");
    setError("");
    finalize(0);
  };

  const reset = () => {
    cart.clear(); setCash(0); setCustomer(GENERAL_CUSTOMER); setMethod("Tunai"); setError(""); setQuery(""); setDone(null);
  };

  return (
    <div>
      <header className="mb-6 flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Kasir / POS</h1>
          <p className="mt-1 text-xs text-neutral-500">Transaksi lebih cepat, pelanggan lebih dekat.</p>
        </div>
        <div className="flex items-center gap-2 rounded-lg border border-neutral-200 bg-white px-4 py-2.5 text-sm font-semibold">
          <CalendarDays className="h-4 w-4 text-neutral-600" aria-hidden /> {formatTanggal(new Date())}
        </div>
      </header>

      {done ? (
        <PaymentSuccess tx={done} onNew={reset} onHistory={() => navigate("/riwayat-transaksi")} />
      ) : (
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_380px]">
          <section>
            <div className="relative">
              <Search className="absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500" aria-hidden />
              <input
                ref={searchRef} value={query} onChange={(e) => setQuery(e.target.value)} aria-label="Cari barang"
                placeholder="Cari nama barang atau pindai barcode...  F2"
                className="h-12 w-full rounded-lg border border-neutral-200 bg-white pl-11 pr-4 text-sm placeholder:text-neutral-400 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15"
              />
            </div>
            <div className="mt-3 flex items-start justify-between gap-3">
              <div className="flex flex-wrap gap-1.5">
                {["", ...categories.map((x) => x.name)].map((c) => (
                  <button
                    key={c || "semua"} type="button" onClick={() => setCategory(c)} aria-pressed={category === c}
                    className={cn("rounded-full px-3 py-1 text-[11px] font-medium transition-colors", category === c ? "bg-brand-600 text-white" : "bg-white text-neutral-600 hover:bg-neutral-200")}
                  >
                    {c || "Semua"}
                  </button>
                ))}
              </div>
              <div role="group" aria-label="Tampilan barang" className="flex shrink-0 overflow-hidden rounded-full border border-neutral-200 bg-white">
                {[
                  { v: "list", Icon: List, label: "Tampilan daftar" },
                  { v: "grid", Icon: LayoutGrid, label: "Tampilan kotak" },
                ].map(({ v, Icon, label }) => (
                  <button
                    key={v} type="button" onClick={() => setView(v)} aria-pressed={view === v} aria-label={label} title={label}
                    className={cn("flex h-7 w-9 items-center justify-center transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-600/30", view === v ? "bg-brand-50 text-brand-700" : "text-neutral-500 hover:bg-neutral-100")}
                  >
                    <Icon className="h-4 w-4" aria-hidden />
                  </button>
                ))}
              </div>
            </div>
            {products.length === 0 ? (
              <p className="mt-4 py-12 text-center text-sm text-neutral-500">Barang tidak ditemukan. Coba ubah kata kunci atau kategori.</p>
            ) : view === "list" ? (
              <div className="mt-4 divide-y divide-neutral-100 overflow-hidden rounded-xl border border-neutral-100 bg-white shadow-sm">
                {products.map((p) => <ProductCard key={p.id} variant="list" product={p} inCart={inCart.has(p.id)} onAdd={cart.add} />)}
              </div>
            ) : (
              <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5">
                {products.map((p) => <ProductCard key={p.id} product={p} inCart={inCart.has(p.id)} onAdd={cart.add} />)}
              </div>
            )}
          </section>

          <CartPanel
            trxNo={trxNo} cart={cart} customer={customer} onPickCustomer={() => setPickerOpen(true)}
            method={method} setMethod={setMethod} cash={cash} setCash={(v) => { setCash(v); setError(""); }}
            selectedPrintDoc={selectedPrintDoc} setSelectedPrintDoc={setSelectedPrintDoc}
            printSize={printSize} setPrintSize={setPrintSize}
            change={change} remaining={remaining} error={error} onPay={pay} onSave={save}
          />
        </div>
      )}

      <CustomerPickerModal open={pickerOpen} onClose={() => setPickerOpen(false)} selectedId={customer.id} onSelect={(c) => { setCustomer(c); setError(""); }} />
    </div>
  );
}

export default function Kasir() {
  return (
    <AdminShell breadcrumb="Kasir / POS">
      <KasirContent />
    </AdminShell>
  );
}
