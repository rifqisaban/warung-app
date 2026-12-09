import { useState } from "react";
import { Check, Package, Plus } from "lucide-react";
import { cn } from "../../utils/cn";
import { formatRupiah } from "../../utils/pos";

/**
 * Barang di halaman Kasir. Dua bentuk (dipilih lewat tombol tampilan, seperti Google Drive):
 * - "grid": kotak dengan foto
 * - "list": satu baris dengan foto kecil
 * Perilaku sama di keduanya: tombol + menambah ke keranjang, tanda centang jika sudah di keranjang,
 * dan barang dengan stok habis dibuat pudar serta tidak bisa ditambah.
 */
export default function ProductCard({ product, inCart, onAdd, variant = "grid" }) {
  const [broken, setBroken] = useState(false);
  const out = product.stock <= 0;

  const photo = (iconClass) =>
    broken || !product.image ? (
      <div className="flex h-full items-center justify-center text-neutral-400"><Package className={iconClass} aria-hidden /></div>
    ) : (
      <img src={product.image} alt={product.name} onError={() => setBroken(true)} className="h-full w-full object-cover" />
    );

  const addButton = (
    <button
      type="button" disabled={out} onClick={() => onAdd(product)} aria-label={`Tambah ${product.name}`}
      className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 transition-colors hover:bg-brand-100 focus:outline-none focus-visible:ring-4 focus-visible:ring-brand-600/20 disabled:cursor-not-allowed"
    >
      <Plus className="h-4 w-4" aria-hidden />
    </button>
  );

  if (variant === "list") {
    return (
      <div className={cn("flex items-center gap-3 px-3 py-2 transition", inCart && "bg-brand-50/60", out && "opacity-50")}>
        <div className="relative h-11 w-11 shrink-0 overflow-hidden rounded-lg bg-neutral-100">
          {photo("h-5 w-5")}
          {inCart && (
            <span className="absolute inset-0 flex items-center justify-center bg-brand-600/70 text-white">
              <Check className="h-4 w-4" aria-hidden />
            </span>
          )}
        </div>
        <div className="min-w-0 flex-1">
          <h3 className="truncate text-sm font-semibold text-neutral-900">{product.name}</h3>
          <p className="truncate text-xs text-neutral-500">{product.unit} · Stok {product.stock}</p>
        </div>
        <span className="shrink-0 font-mono text-sm font-bold text-neutral-900">{formatRupiah(product.price)}</span>
        {addButton}
      </div>
    );
  }

  return (
    <div className={cn("rounded-xl border bg-white p-2.5 transition", inCart ? "border-brand-600 ring-1 ring-brand-600" : "border-neutral-100 shadow-sm", out && "opacity-50")}>
      <div className="relative aspect-[4/3] overflow-hidden rounded-lg bg-neutral-100">
        {photo("h-8 w-8")}
        {inCart && (
          <span className="absolute right-1.5 top-1.5 flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-white">
            <Check className="h-3.5 w-3.5" aria-hidden />
          </span>
        )}
      </div>
      <h3 className="mt-2 truncate text-sm font-semibold text-neutral-900" title={product.name}>{product.name}</h3>
      <p className="truncate text-xs text-neutral-500">{product.unit} · Stok {product.stock}</p>
      <div className="mt-1.5 flex items-center justify-between gap-2">
        <span className="truncate font-mono text-sm font-bold text-neutral-900">{formatRupiah(product.price)}</span>
        {addButton}
      </div>
    </div>
  );
}
