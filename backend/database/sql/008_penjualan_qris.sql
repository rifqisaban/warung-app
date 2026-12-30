-- Penjualan (Kasir & pelunasan): tambah metode pembayaran "qris".
BEGIN;

ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_payment_method_check;
ALTER TABLE sales ADD CONSTRAINT sales_payment_method_check CHECK (payment_method IN ('tunai', 'transfer', 'qris'));
ALTER TABLE sale_payments DROP CONSTRAINT IF EXISTS sale_payments_method_check;
ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_method_check CHECK (method IN ('tunai', 'transfer', 'qris'));

COMMIT;
