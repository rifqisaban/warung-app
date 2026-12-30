import { Fragment, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { AlertTriangle, ChevronRight, Plus, Search } from "lucide-react";
import { Badge, Button, Card, Pagination, Select } from "../lib/components/ui";
import AdminShell from "../lib/components/layout/AdminShell";
import SupplierFormModal from "../lib/components/purchase/SupplierFormModal";
import { cn } from "../lib/utils/cn";
import { formatRupiah } from "../lib/utils/pos";
import { formatDateShort } from "../lib/utils/purchase";
import { usePurchase } from "../lib/stores/PurchaseContext";

const PAGE_SIZE = 8;
const FILTER_OPTIONS = [
  { value: "all", label: "Semua pemasok" },
  { value: "unpaid", label: "Belum Lunas" },
  { value: "paid", label: "Lunas" },
];

const StatusBadge = ({ unpaid }) => <Badge variant={unpaid ? "danger" : "brand"}>{unpaid ? "Belum Lunas" : "Lunas"}</Badge>;

const Stat = ({ title, value, sub }) => (
  <Card className="p-5">
    <p className="text-xs text-neutral-500">{title}</p>
    <p className="mt-2 text-3xl font-bold text-brand-900">{value}</p>
    <p className="mt-2 text-xs text-neutral-500">{sub}</p>
  </Card>
);

const EMPTY = { invoices: [], debt: 0 };

/** Isi baris yang dibuka: ringkasan utang ke pemasok dan faktur yang belum lunas. */
function SupplierInspection({ supplier, summary, onOpen }) {
  const unpaid = summary.invoices.filter((p) => p.debt > 0);
  const hasDebt = summary.debt > 0;

  return (
    <div className="rounded-lg border border-neutral-200 bg-white p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 className="text-sm font-bold text-neutral-900">Ringkasan utang ke pemasok</h3>
          <p className="mt-0.5 text-xs text-neutral-500">Dihitung dari sisa semua faktur pembelian {supplier.name} yang belum lunas.</p>
        </div>
        {summary.invoices.length > 0 && (
          <Button fullWidth={false} size="sm" onClick={() => onOpen((unpaid[0] ?? summary.invoices[0]).id)}>
            {hasDebt ? "Lihat faktur belum lunas" : "Lihat faktur terakhir"}
          </Button>
        )}
      </div>

      {summary.invoices.length === 0 ? (
        <p className="mt-4 rounded-lg bg-neutral-50 p-4 text-xs text-neutral-500">Pemasok ini belum memiliki faktur pembelian.</p>
      ) : (
        <>
          <dl className="mt-4 space-y-2.5 rounded-lg border border-neutral-200 bg-neutral-50 p-4 text-xs">
            <div className="flex justify-between gap-4"><dt className="text-neutral-500">Total faktur</dt><dd className="font-mono">{summary.invoices.length}</dd></div>
            <div className="flex justify-between gap-4"><dt className="text-neutral-500">Faktur belum lunas</dt><dd className="font-mono">{unpaid.length}</dd></div>
            <div className="flex justify-between gap-4">
              <dt className="text-neutral-500">Akumulasi sisa utang</dt>
              <dd className={cn("font-mono font-semibold", hasDebt && "text-red-600")}>{formatRupiah(summary.debt)}</dd>
            </div>
            <div className="flex items-center justify-between gap-4">
              <dt className="text-neutral-500">Status pemasok</dt>
              <dd><StatusBadge unpaid={hasDebt} /></dd>
            </div>
          </dl>

          {hasDebt && (
            <div className="mt-4">
              <h4 className="mb-2 text-xs font-semibold text-neutral-900">Faktur belum lunas</h4>
              <ul className="divide-y divide-neutral-100 rounded-lg border border-neutral-200 text-xs">
                {unpaid.map((p) => (
                  <li key={p.id}>
                    <button type="button" onClick={() => onOpen(p.id)} className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-neutral-50">
                      <div className="min-w-0">
                        <p className="font-mono">#{p.purchaseNo}</p>
                        <p className="text-neutral-500">{formatDateShort(p.date)} · total {formatRupiah(p.total)}, dibayar {formatRupiah(p.paid)}</p>
                      </div>
                      <span className="shrink-0 font-mono font-semibold text-red-600">{formatRupiah(p.debt)}</span>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </>
      )}
    </div>
  );
}

/** Daftar pemasok (khusus admin): tambah & edit. Tidak ada hapus supaya riwayat faktur dan utang tetap utuh. */
function DaftarPemasokContent() {
  const navigate = useNavigate();
  const { suppliers, purchases, addSupplier, updateSupplier, loading } = usePurchase();
  const [q, setQ] = useState("");
  const [filter, setFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [expandedId, setExpandedId] = useState(null);
  const [form, setForm] = useState({ open: false, supplier: null });

  // Faktur & sisa utang per pemasok, dari faktur yang tidak dibatalkan
  const summaries = useMemo(() => {
    const m = new Map();
    for (const p of purchases) {
      if (p.cancelled) continue;
      const s = m.get(p.supplierId) ?? { invoices: [], debt: 0 };
      m.set(p.supplierId, { invoices: [...s.invoices, p], debt: s.debt + p.debt });
    }
    return m;
  }, [purchases]);
  const summary = (id) => summaries.get(id) ?? EMPTY;

  const filtered = useMemo(() => {
    const k = q.trim().toLowerCase();
    return suppliers.filter((s) => {
      const unpaid = (summaries.get(s.id) ?? EMPTY).debt > 0;
      return (!k || s.name.toLowerCase().includes(k) || s.phone.includes(k)) && (filter === "all" || (filter === "unpaid" ? unpaid : !unpaid));
    });
  }, [suppliers, summaries, q, filter]);
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const owed = suppliers.filter((s) => summary(s.id).debt > 0);
  const totalDebt = owed.reduce((sum, s) => sum + summary(s.id).debt, 0);

  const toggle = (id) => setExpandedId((cur) => (cur === id ? null : id));
  const changePage = (n) => { setPage(n); setExpandedId(null); };
  const close = () => setForm({ open: false, supplier: null });
  const save = async (values) => {
    await (form.supplier ? updateSupplier(form.supplier.id, values) : addSupplier(values));
    close();
  };

  return (
    <div>
      <header className="mb-5 flex items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Daftar Pemasok</h1>
          <p className="mt-1 text-xs text-neutral-500">Pantau data pemasok, alamat, nomor telepon, dan sisa utang pembelian.</p>
        </div>
        <Button fullWidth={false} onClick={() => setForm({ open: true, supplier: null })}>
          <Plus className="h-4 w-4" aria-hidden /> Tambah pemasok
        </Button>
      </header>

      {owed.length > 0 && (
        <div role="status" className="mb-5 flex items-center gap-3 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-700">
          <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden />
          {owed.length} pemasok masih punya faktur Belum Lunas. Pilih nama pemasok untuk melihat ringkasan utangnya.
        </div>
      )}

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_300px]">
        <Card className="p-5">
          <h2 className="mb-4 text-base font-bold">Daftar pemasok</h2>
          <div className="mb-4 flex flex-wrap gap-2">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500" aria-hidden />
              <input
                value={q} onChange={(e) => { setQ(e.target.value); changePage(1); }} placeholder="Cari pemasok..." aria-label="Cari pemasok"
                className="h-11 w-full rounded-lg border border-neutral-200 pl-10 pr-3 text-sm placeholder:text-neutral-400 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15"
              />
            </div>
            <div className="w-48">
              <Select aria-label="Filter status" options={FILTER_OPTIONS} value={filter} onChange={(e) => { setFilter(e.target.value); changePage(1); }} />
            </div>
          </div>

          <div className="overflow-x-auto rounded-lg border border-neutral-100">
            <table className="w-full min-w-[640px] text-left text-sm">
              <thead className="bg-neutral-100 text-[11px] uppercase text-neutral-500">
                <tr>
                  {["Nama pemasok", "Alamat", "No. telepon", "Status utang", "Aksi"].map((h) => (
                    <th key={h} className="px-4 py-3 font-semibold">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-neutral-100">
                {rows.map((s) => {
                  const sum = summary(s.id);
                  const open = expandedId === s.id;
                  const panelId = `pemasok-${s.id}`;
                  return (
                    <Fragment key={s.id}>
                      <tr onClick={() => toggle(s.id)} className={cn("cursor-pointer transition-colors", open ? "bg-brand-50" : "hover:bg-neutral-50")}>
                        <td className="px-4 py-3.5">
                          {/* Tombol sungguhan agar bisa dioperasikan dengan keyboard; klik ditangani oleh baris */}
                          <button
                            type="button" aria-expanded={open} aria-controls={panelId}
                            className="flex items-center gap-2 text-left text-sm font-semibold focus:outline-none focus-visible:ring-4 focus-visible:ring-brand-600/20"
                          >
                            <ChevronRight className={cn("h-4 w-4 shrink-0 text-neutral-500 transition-transform", open && "rotate-90 text-brand-700")} aria-hidden />
                            {s.name}
                          </button>
                        </td>
                        <td className="px-4 py-3.5 text-xs text-neutral-600">{s.address || "-"}</td>
                        <td className="px-4 py-3.5 font-mono text-xs">{s.phone || "-"}</td>
                        <td className="px-4 py-3.5"><StatusBadge unpaid={sum.debt > 0} /></td>
                        <td className="px-4 py-3.5 text-xs">
                          <button type="button" className="font-medium text-brand-600 hover:underline" onClick={(e) => { e.stopPropagation(); setForm({ open: true, supplier: s }); }}>Edit</button>
                        </td>
                      </tr>

                      {open && (
                        <tr id={panelId} className="!border-t-0 bg-brand-50">
                          <td colSpan={5} className="px-4 pb-4 pt-0">
                            <SupplierInspection supplier={s} summary={sum} onOpen={(id) => navigate(`/pembelian/${id}`)} />
                          </td>
                        </tr>
                      )}
                    </Fragment>
                  );
                })}
                {rows.length === 0 && (
                  <tr><td colSpan={5} className="py-10 text-center text-sm text-neutral-500">{loading ? "Memuat…" : "Pemasok tidak ditemukan."}</td></tr>
                )}
              </tbody>
            </table>
          </div>
          <Pagination className="mt-4" page={page} pageCount={pageCount} total={filtered.length} pageSize={PAGE_SIZE} onChange={changePage} itemLabel="pemasok" />
        </Card>

        <aside className="space-y-4">
          <Stat title="Total pemasok" value={suppliers.length} sub="Pemasok terdaftar" />
          <Stat title="Pemasok Belum Lunas" value={owed.length} sub="Masih ada utang pembelian" />
          <Stat title="Sisa utang total" value={formatRupiah(totalDebt)} sub={`${owed.length} pemasok`} />
        </aside>
      </div>

      <SupplierFormModal open={form.open} supplier={form.supplier} onSave={save} onClose={close} />
    </div>
  );
}

export default function DaftarPemasok() {
  return (
    <AdminShell breadcrumb="Daftar Pemasok">
      <DaftarPemasokContent />
    </AdminShell>
  );
}
