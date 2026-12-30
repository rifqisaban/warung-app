-- Pembayaran pembelian: metode "cek" (Cek / Giro) diganti "qris".
BEGIN;

UPDATE purchase_payments SET method = 'qris' WHERE method = 'cek';
ALTER TABLE purchase_payments DROP CONSTRAINT IF EXISTS purchase_payments_method_check;
ALTER TABLE purchase_payments ADD CONSTRAINT purchase_payments_method_check CHECK (method IN ('transfer_bank', 'tunai', 'qris'));

COMMIT;
