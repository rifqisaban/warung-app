import { useCallback, useEffect, useMemo, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { CalendarDays, ChevronDown, ChevronUp, FileText, Pencil, Printer, Search, Wallet, XCircle } from "lucide-react";
import { Badge, Button, Card, Input, Pagination, Select } from "../lib/components/ui";
import { cn } from "../lib/utils/cn";
import { INVOICE_SIZES, formatAngka, formatJam, formatRupiah, formatTanggal, formatTglJam, getInvoiceSize, printDoc, setInvoiceSize, toInputDate } from "../lib/utils/pos";
import { api } from "../lib/api";
import { useStockAdjust } from "../lib/hooks/useCatalog";
import { useStock } from "../lib/stores/StockContext";
import AdminShell from "../lib/components/layout/AdminShell";
import { remainingOf, statusOf, STATUS_VARIANT } from "../lib/utils/transaction";
import { addSalePayment, cancelSale, fetchSale, fetchSales, fetchSalesSummary } from "../lib/utils/sales";
import ReceiptPreview from "../lib/components/pos/ReceiptPreview";
import InvoiceDocument from "../lib/components/pos/InvoiceDocument";
import EditPaymentModal from "../lib/components/transaksi/EditPaymentModal";
import CancelTransactionModal from "../lib/components/transaksi/CancelTransactionModal";

const PAGE_SIZES = [10, 25, 50];
const METHOD_OPTIONS = [{ value: "", label: "Semua metode" }, { value: "Tunai", label: "Tunai" }, { value: "TF", label: "Transfer" }, { value: "QRIS", label: "QRIS" }];
const STATUS_OPTIONS = [{ value: "", label: "Semua status" }, { value: "Lunas", label: "Lunas" }, { value: "Belum Lunas", label: "Belum Lunas" }, { value: "Dibatalkan", label: "Dibatalkan" }];

const daysAgo = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return toInputDate(d); };
const monthStart = () => { const d = new Date(); return toInputDate(new Date(d.getFullYear(), d.getMonth(), 1)); };
const parseDate = (s) => new Date(s + "T00:00");

const DATE_PRESETS = [
  { key: "today", label: "Hari ini", range: () => [toInputDate(), toInputDate()] },
  { key: "7d", label: "7 hari", range: () => [daysAgo(6), toInputDate()] },
  { key: "month", label: "Bulan ini", range: () => [monthStart(), toInputDate()] },
  { key: "all", label: "Semua", range: () => ["", ""] },
];

function rangeLabel(from, to) {
  const today = toInputDate();
  if (!from && !to) return "Semua tanggal";
  if (from === to) return from === today ? "Hari ini" : formatTanggal(parseDate(from));
  if (!to) return `Sejak ${formatTanggal(parseDate(from))}`;
  if (!from) return `Sampai ${formatTanggal(parseDate(to))}`;
  return `${formatTanggal(parseDate(from))} – ${formatTanggal(parseDate(to))}`;
}

// Klik di mana saja pada kotak tanggal langsung membuka kalender (bukan hanya ikonnya)
const openPicker = (e) => { try { e.currentTarget.showPicker?.(); } catch { /* browser lama: tetap bisa diketik */ } };

function DateField(props) {
  return <Input type="date" onClick={openPicker} inputClassName="cursor-pointer" {...props} />;
}

function Stat({ title, value, sub }) {
  return (
    <Card className="p-5">
      <p className="text-xs text-neutral-500">{title}</p>
      <p className="mt-2 font-mono text-3xl font-bold text-brand-900">{value}</p>
      <p className="mt-2 text-xs text-neutral-500">{sub}</p>
    </Card>
  );
}

/**
 * Pratinjau struk yang dipotong (± setengah) supaya tombol pengelolaan di bawahnya tidak jauh.
 * Hanya tampilan: struk yang DICETAK tetap lengkap (salinan terpisah di .print-receipt).
 * Dipasang dengan key = id transaksi, jadi kembali terpotong setiap pindah transaksi.
 */
function ReceiptPeek({ tx }) {
  const [full, setFull] = useState(false);
  return (
    <div>
      <div className={cn("relative overflow-hidden rounded-lg border border-neutral-100 bg-neutral-50 p-3", !full && "max-h-72")}>
        <ReceiptPreview tx={tx} />
        {!full && <div aria-hidden className="pointer-events-none absolute inset-x-0 bottom-0 h-20 bg-gradient-to-t from-neutral-50 to-transparent" />}
      </div>
      <button
        type="button" onClick={() => setFull((v) => !v)} aria-expanded={full}
        className="mt-1.5 flex w-full items-center justify-center gap-1 rounded-md py-1 text-xs font-semibold text-brand-700 hover:bg-brand-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-600/30"
      >
        {full ? <>Sembunyikan <ChevronUp className="h-3.5 w-3.5" aria-hidden /></> : <>Lihat struk lengkap <ChevronDown className="h-3.5 w-3.5" aria-hidden /></>}
      </button>
    </div>
  );
}

function RiwayatTransaksiContent() {
  const navigate = useNavigate();
  const location = useLocation();
  const adjustStock = useStockAdjust();
  const { categories } = useStock();

  const [q, setQ] = useState(location.state?.search ?? "");
  const [debouncedQ, setDebouncedQ] = useState(q);
  const [method, setMethod] = useState("");
  const [status, setStatus] = useState(location.state?.status ?? "");
  const [categoryId, setCategoryId] = useState("");
  const [cashierId, setCashierId] = useState("");
  const [cashiers, setCashiers] = useState([]);
  // Dibuka dari Daftar Pelanggan (cari nama) -> semua tanggal, supaya transaksi lama ikut tampil
  const [dateFrom, setDateFrom] = useState(location.state?.search ? "" : toInputDate());
  const [dateTo, setDateTo] = useState(location.state?.search ? "" : toInputDate());
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(PAGE_SIZES[0]);
  const [selectedId, setSelectedId] = useState(location.state?.selectedId ?? null);
  const [payOpen, setPayOpen] = useState(false);
  const [cancelOpen, setCancelOpen] = useState(false);
  const [invoiceSize, setInvoiceSizeState] = useState(getInvoiceSize);

  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState({ total: 0, page_count: 1 });
  const [stats, setStats] = useState({ net: 0, lunas: 0, lunas_count: 0, unpaid: 0, unpaid_count: 0 });
  const [detail, setDetail] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [actionError, setActionError] = useState(""); // gagal simpan pelunasan / pembatalan
  const [version, setVersion] = useState(0); // naik setelah edit pembayaran / pembatalan -> muat ulang
  const reload = useCallback(() => setVersion((v) => v + 1), []);

  const categoryOptions = useMemo(
    () => [{ value: "", label: "Semua jenis barang" }, ...categories.map((c) => ({ value: String(c.id), label: c.name }))],
    [categories]
  );
  const cashierOptions = useMemo(
    () => [{ value: "", label: "Semua kasir" }, ...cashiers.map((u) => ({ value: String(u.id), label: u.is_active === false ? `${u.name} (nonaktif)` : u.name }))],
    [cashiers]
  );

  useEffect(() => {
    api("/api/employees").then((r) => setCashiers(r.data ?? [])).catch(() => {});
  }, []);

  const activePreset = DATE_PRESETS.find((p) => { const [f, t] = p.range(); return f === dateFrom && t === dateTo; })?.key;
  const singleDay = dateFrom !== "" && dateFrom === dateTo;
  const periodText = rangeLabel(dateFrom, dateTo).replace(/^Hari ini$/, "hari ini").replace(/^Semua tanggal$/, "semua tanggal");
  const setRange = (from, to) => { setDateFrom(from); setDateTo(to); setPage(1); };
  // Tanggal awal tidak boleh melewati tanggal akhir (dan sebaliknya): ujung lainnya ikut digeser
  const changeFrom = (v) => setRange(v, v && dateTo && v > dateTo ? v : dateTo);
  const changeTo = (v) => setRange(v && dateFrom && v < dateFrom ? v : dateFrom, v);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedQ(q), 300);
    return () => clearTimeout(t);
  }, [q]);

  // Kartu statistik mengikuti rentang tanggal & filter daftar (kecuali status)
  useEffect(() => {
    let active = true;
    fetchSalesSummary({ dateFrom, dateTo, method, q: debouncedQ, categoryId, cashierId })
      .then((s) => { if (active) setStats(s); })
      .catch(() => {});
    return () => { active = false; };
  }, [dateFrom, dateTo, method, debouncedQ, categoryId, cashierId, version]);

  useEffect(() => {
    let active = true;
    setLoading(true);
    fetchSales({ dateFrom, dateTo, method, status, q: debouncedQ, categoryId, cashierId, page, perPage: pageSize })
      .then((res) => { if (active) { setRows(res.rows); setMeta(res.meta); setError(""); } })
      .catch((e) => { if (active) { setRows([]); setError(e.message); } })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [dateFrom, dateTo, method, status, debouncedQ, categoryId, cashierId, page, pageSize, version]);

  // Detail (item, pembayaran, riwayat perubahan) diambil saat baris dipilih
  const selectedKey = (Number.isInteger(selectedId) ? selectedId : null) ?? rows[0]?.id ?? null;
  useEffect(() => {
    if (selectedKey == null) return setDetail(null);
    let active = true;
    fetchSale(selectedKey)
      .then((tx) => { if (active) setDetail(tx); })
      .catch(() => { if (active) { setDetail(null); if (selectedId != null) setSelectedId(null); } });
    return () => { active = false; };
  }, [selectedKey, version]);

  const pageCount = meta.page_count;
  const selected = detail && detail.id === selectedKey ? detail : null;
  const sStatus = selected ? statusOf(selected) : null;
  const reset = (fn) => (v) => { fn(v); setPage(1); };

  const submitPayment = async (pay) => {
    try {
      await addSalePayment(selected.id, pay);
      setActionError("");
    } catch (e) {
      setActionError(e.message);
    }
    reload();
  };

  const confirmCancel = async (reason) => {
    try {
      await cancelSale(selected.id, reason);
      adjustStock(Object.fromEntries(selected.items.map((i) => [i.id, i.qty])));
      setActionError("");
    } catch (e) {
      setActionError(e.message);
    }
    reload();
  };

  return (
    <div>
      <header className="mb-6 flex items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Riwayat Transaksi</h1>
          <p className="mt-1 text-xs text-neutral-500">Setiap transaksi tercatat, setiap perubahan terlacak.</p>
        </div>
        <div className="flex flex-col items-end gap-2">
          <div className="flex items-center gap-2">
            <div className="w-40"><DateField aria-label="Dari tanggal" value={dateFrom} max={toInputDate()} onChange={(e) => changeFrom(e.target.value)} /></div>
            <span className="text-xs text-neutral-500">s/d</span>
            <div className="w-40"><DateField aria-label="Sampai tanggal" value={dateTo} max={toInputDate()} onChange={(e) => changeTo(e.target.value)} /></div>
          </div>
          <div className="flex gap-1" role="group" aria-label="Pilihan cepat rentang tanggal">
            {DATE_PRESETS.map((p) => (
              <button key={p.key} type="button" aria-pressed={activePreset === p.key} onClick={() => setRange(...p.range())}
                className={cn("rounded-full border px-3 py-1 text-[11px] font-semibold transition-colors",
                  activePreset === p.key ? "border-brand-600 bg-brand-600 text-white" : "border-neutral-200 bg-white text-neutral-600 hover:bg-neutral-50")}>
                {p.label}
              </button>
            ))}
          </div>
        </div>
      </header>

      <div className="grid gap-4 md:grid-cols-3">
        <Stat title={`Penjualan bersih · ${periodText}`} value={formatAngka(stats.net)} sub="Tidak termasuk transaksi dibatalkan" />
        <Stat title={`Transaksi Lunas · ${periodText}`} value={formatAngka(stats.lunas)} sub={`${stats.lunas_count} Transaksi`} />
        <Stat title={`Transaksi Belum Lunas · ${periodText}`} value={formatAngka(stats.unpaid)} sub={`${stats.unpaid_count} Transaksi (sisa tagihan)`} />
      </div>
      {(actionError || error) && <p role="alert" className="mt-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-xs text-red-700">{actionError || error}</p>}

      <div className="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_400px]">
        <Card className="p-5">
          <div className="mb-4 flex items-center justify-between">
            <h2 className="text-base font-bold">Daftar transaksi</h2>
            <span className="text-xs font-semibold text-brand-600">{rangeLabel(dateFrom, dateTo)}</span>

          </div>
          <div className="mb-4 flex flex-wrap gap-2">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500" aria-hidden />
              <input value={q} onChange={(e) => reset(setQ)(e.target.value)} placeholder="Cari nomor transaksi atau pelanggan..." aria-label="Cari transaksi atau pelanggan"
                className="h-11 w-full rounded-lg border border-neutral-200 pl-10 pr-3 text-sm placeholder:text-neutral-400 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15" />
            </div>
            <div className="w-44"><Select aria-label="Filter jenis barang" options={categoryOptions} value={categoryId} onChange={(e) => reset(setCategoryId)(e.target.value)} /></div>
            <div className="w-40"><Select aria-label="Filter kasir" options={cashierOptions} value={cashierId} onChange={(e) => reset(setCashierId)(e.target.value)} /></div>
            <div className="w-40"><Select aria-label="Filter metode" options={METHOD_OPTIONS} value={method} onChange={(e) => reset(setMethod)(e.target.value)} /></div>
            <div className="w-40"><Select aria-label="Filter status" options={STATUS_OPTIONS} value={status} onChange={(e) => reset(setStatus)(e.target.value)} /></div>
          </div>

          <div className="overflow-x-auto rounded-lg border border-neutral-100">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="bg-neutral-100 text-[11px] uppercase text-neutral-500">
                <tr>{[singleDay ? "Transaksi / Jam" : "Transaksi / Waktu", "Metode", "Total", "Pembayaran", "Pelanggan", "Kasir"].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr>
              </thead>
              <tbody className="divide-y divide-neutral-100">
                {rows.map((t) => {
                  const st = statusOf(t);
                  const active = t.id === selectedKey;
                  return (
                    <tr key={t.id} onClick={() => setSelectedId(t.id)} className={cn("cursor-pointer hover:bg-neutral-50", active && "bg-brand-50 hover:bg-brand-50")}>
                      <td className="px-4 py-3">
                        <p className={cn("font-mono text-xs font-bold", st === "Belum Lunas" ? "text-red-600" : "text-neutral-900")}>#{t.no}</p>
                        <p className="text-[11px] text-neutral-500">{singleDay ? formatJam(t.date) : formatTglJam(t.date)} · {t.units} item</p>
                      </td>
                      <td className="px-4 py-3 text-xs">{t.method}</td>
                      <td className={cn("px-4 py-3 font-mono text-xs", st === "Belum Lunas" && "text-red-600")}>
                        {st === "Belum Lunas" ? `- ${formatRupiah(remainingOf(t))}` : formatRupiah(t.total)}
                      </td>
                      <td className="px-4 py-3"><Badge variant={STATUS_VARIANT[st]}>{st}</Badge></td>
                      <td className="px-4 py-3 text-xs">{t.customer.name}</td>
                      <td className="px-4 py-3 text-xs text-neutral-600">{t.cashier || "-"}</td>
                    </tr>
                  );
                })}
                {rows.length === 0 && <tr><td colSpan={6}className="py-10 text-center text-sm text-neutral-500">{loading ? "Memuat transaksi..." : "Tidak ada transaksi yang cocok."}</td></tr>}
              </tbody>
            </table>
          </div>
          <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
            <Pagination className="flex-1" page={page} pageCount={pageCount} total={meta.total} pageSize={pageSize} onChange={setPage} itemLabel="transaksi" />
            <label className="flex items-center gap-2 text-[11px] text-neutral-500">
              Per halaman
              <select value={pageSize} onChange={(e) => { setPageSize(Number(e.target.value)); setPage(1); }}
                className="h-7 rounded-md border border-neutral-200 bg-white px-1.5 text-xs text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15">
                {PAGE_SIZES.map((n) => <option key={n} value={n}>{n}</option>)}
              </select>
            </label>
          </div>
        </Card>

        <Card className="p-5">
          {selected ? (
            <>
              <div className="mb-4 flex items-center justify-between">
                <h2 className="text-base font-bold">Detail transaksi</h2>
                <Badge variant={STATUS_VARIANT[sStatus]}>{sStatus}</Badge>
              </div>
              <ReceiptPeek key={selected.id} tx={selected} />

              <div className="mt-3 grid grid-cols-2 gap-2">
                <Button onClick={() => printDoc("receipt")}><Printer className="h-4 w-4" aria-hidden /> Cetak struk</Button>
                <Button variant="outline" onClick={() => printDoc("invoice", invoiceSize)}><FileText className="h-4 w-4" aria-hidden /> Cetak faktur {invoiceSize}</Button>
              </div>
              {/* Ukuran faktur diingat di komputer ini (sama dengan pilihan di Kasir) */}
              <div className="mt-2 flex items-center justify-end gap-2 text-xs text-neutral-500">
                Ukuran faktur
                <div role="group" aria-label="Ukuran faktur" className="flex overflow-hidden rounded-lg border border-neutral-200 bg-white">
                  {INVOICE_SIZES.map((s) => (
                    <button
                      key={s} type="button" aria-pressed={invoiceSize === s} onClick={() => { setInvoiceSizeState(s); setInvoiceSize(s); }}
                      className={cn("px-3 py-1 font-semibold transition-colors", invoiceSize === s ? "bg-brand-50 text-brand-700" : "text-neutral-500 hover:bg-neutral-100")}
                    >
                      {s}
                    </button>
                  ))}
                </div>
              </div>

              {!selected.cancelled && (
                <div className="mt-4 rounded-lg border border-neutral-100 bg-neutral-50 p-4">
                  <h3 className="mb-3 text-sm font-bold">Pengelolaan transaksi</h3>
                  <div className="space-y-2">
                    <Button variant="outline" onClick={() => navigate(`/riwayat-transaksi/${selected.id}/edit`)}><Pencil className="h-4 w-4" aria-hidden /> Edit transaksi</Button>
                    {remainingOf(selected) > 0 && (
                      <Button variant="outline" onClick={() => setPayOpen(true)}><Wallet className="h-4 w-4" aria-hidden /> Edit pembayaran</Button>
                    )}
                    <Button variant="danger" onClick={() => setCancelOpen(true)}><XCircle className="h-4 w-4" aria-hidden /> Batalkan transaksi</Button>
                  </div>
                </div>
              )}
              {selected.history.length > 0 && (
                <div className="mt-4">
                  <h3 className="mb-2 flex items-center gap-1.5 text-xs font-bold"><CalendarDays className="h-3.5 w-3.5" aria-hidden /> Riwayat perubahan</h3>
                  <ul className="space-y-1.5 text-xs text-neutral-600">
                    {selected.history.map((h, i) => (
                      <li key={i} className="rounded-lg bg-neutral-50 px-3 py-2"><span className="font-semibold capitalize">{{ edit: "Ubah barang", payment: "Pelunasan", cancel: "Dibatalkan" }[h.type]}</span> · {formatJam(h.at)} — {h.reason}</li>
                    ))}
                  </ul>
                </div>
              )}
              <div className="print-receipt hidden"><ReceiptPreview tx={selected} /></div>
              <InvoiceDocument tx={selected} />
            </>
          ) : (
            <p className="py-16 text-center text-sm text-neutral-500">{selectedKey != null ? "Memuat detail..." : "Pilih transaksi untuk melihat detail."}</p>
          )}
        </Card>
      </div>

      <EditPaymentModal open={payOpen} tx={selected} onClose={() => setPayOpen(false)} onSubmit={submitPayment} />
      <CancelTransactionModal open={cancelOpen} tx={selected} onClose={() => setCancelOpen(false)} onConfirm={confirmCancel} />
    </div>
  );
}

export default function RiwayatTransaksi() {
  return (
    <AdminShell breadcrumb="Riwayat Transaksi">
      <RiwayatTransaksiContent />
    </AdminShell>
  );
}
