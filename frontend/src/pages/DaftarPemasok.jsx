import { useMemo, useState } from "react";
import { Plus, Search } from "lucide-react";
import { Button, Card, Pagination } from "../lib/components/ui";
import AdminShell from "../lib/components/layout/AdminShell";
import SupplierFormModal from "../lib/components/purchase/SupplierFormModal";
import { cn } from "../lib/utils/cn";
import { formatRupiah } from "../lib/utils/pos";
import { usePurchase } from "../lib/stores/PurchaseContext";

const PAGE_SIZE = 8;

const Stat = ({ title, value, sub }) => (
  <Card className="p-5">
    <p className="text-xs text-neutral-500">{title}</p>
    <p className="mt-2 text-3xl font-bold text-brand-900">{value}</p>
    <p className="mt-2 text-xs text-neutral-500">{sub}</p>
  </Card>
);

/** Daftar pemasok (khusus admin): tambah & edit. Tidak ada hapus supaya riwayat faktur dan utang tetap utuh. */
function DaftarPemasokContent() {
  const { suppliers, purchases, addSupplier, updateSupplier, loading } = usePurchase();
  const [q, setQ] = useState("");
  const [page, setPage] = useState(1);
  const [form, setForm] = useState({ open: false, supplier: null });

  // Jumlah faktur & sisa utang per pemasok, dari faktur yang tidak dibatalkan
  const stats = useMemo(() => {
    const m = new Map();
    for (const p of purchases) {
      if (p.cancelled) continue;
      const s = m.get(p.supplierId) ?? { count: 0, debt: 0 };
      m.set(p.supplierId, { count: s.count + 1, debt: s.debt + p.debt });
    }
    return m;
  }, [purchases]);
  const statOf = (id) => stats.get(id) ?? { count: 0, debt: 0 };

  const filtered = useMemo(() => {
    const k = q.trim().toLowerCase();
    return suppliers.filter((s) => !k || s.name.toLowerCase().includes(k) || s.phone.includes(k));
  }, [suppliers, q]);
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const rows = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const owed = suppliers.filter((s) => statOf(s.id).debt > 0);
  const totalDebt = owed.reduce((sum, s) => sum + statOf(s.id).debt, 0);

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
          <p className="mt-1 text-xs text-neutral-500">Kelola data pemasok dan pantau sisa utang pembelian.</p>
        </div>
        <Button fullWidth={false} onClick={() => setForm({ open: true, supplier: null })}>
          <Plus className="h-4 w-4" aria-hidden /> Tambah pemasok
        </Button>
      </header>

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_300px]">
        <Card className="p-5">
          <h2 className="mb-4 text-base font-bold">Daftar pemasok</h2>
          <div className="relative mb-4">
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500" aria-hidden />
            <input
              value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} placeholder="Cari nama atau nomor telepon..." aria-label="Cari pemasok"
              className="h-11 w-full rounded-lg border border-neutral-200 pl-10 pr-3 text-sm placeholder:text-neutral-400 focus:border-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-600/15"
            />
          </div>

          <div className="overflow-x-auto rounded-lg border border-neutral-100">
            <table className="w-full min-w-[680px] text-left text-sm">
              <thead className="bg-neutral-100 text-[11px] uppercase text-neutral-500">
                <tr>
                  {["Nama pemasok", "Alamat", "No. telepon", "Faktur", "Sisa utang", "Aksi"].map((h) => (
                    <th key={h} className="px-4 py-3 font-semibold">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-neutral-100">
                {rows.map((s) => {
                  const st = statOf(s.id);
                  return (
                    <tr key={s.id} className="hover:bg-neutral-50">
                      <td className="px-4 py-3.5 font-semibold">{s.name}</td>
                      <td className="px-4 py-3.5 text-xs text-neutral-600">{s.address || "-"}</td>
                      <td className="px-4 py-3.5 font-mono text-xs">{s.phone || "-"}</td>
                      <td className="px-4 py-3.5 font-mono text-xs">{st.count}</td>
                      <td className={cn("px-4 py-3.5 font-mono text-xs", st.debt > 0 ? "font-semibold text-red-600" : "text-neutral-500")}>{formatRupiah(st.debt)}</td>
                      <td className="px-4 py-3.5 text-xs">
                        <button type="button" className="font-medium text-brand-600 hover:underline" onClick={() => setForm({ open: true, supplier: s })}>Edit</button>
                      </td>
                    </tr>
                  );
                })}
                {rows.length === 0 && (
                  <tr><td colSpan={6} className="py-10 text-center text-sm text-neutral-500">{loading ? "Memuat…" : "Pemasok tidak ditemukan."}</td></tr>
                )}
              </tbody>
            </table>
          </div>
          <Pagination className="mt-4" page={page} pageCount={pageCount} total={filtered.length} pageSize={PAGE_SIZE} onChange={setPage} itemLabel="pemasok" />
        </Card>

        <aside className="space-y-4">
          <Stat title="Total pemasok" value={suppliers.length} sub="Pemasok terdaftar" />
          <Stat title="Pemasok belum dilunasi" value={owed.length} sub="Masih ada utang pembelian" />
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
