-- =====================================================================
-- Saklar fitur chatbot di Pengaturan Profil Toko (khusus admin).
--
-- AMAN DIJALANKAN BERULANG KALI (idempotent).
--
-- chatbot_enabled = FALSE: tombol chatbot disembunyikan di semua akun & perangkat, dan
-- POST /api/chatbot ditolak (403). Bawaan TRUE, jadi toko yang sudah ada tidak berubah.
-- =====================================================================

BEGIN;

ALTER TABLE store_profiles ADD COLUMN IF NOT EXISTS chatbot_enabled BOOLEAN NOT NULL DEFAULT TRUE;

COMMIT;
