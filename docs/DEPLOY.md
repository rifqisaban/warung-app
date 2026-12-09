# Deploy Warung secara online (gratis)

Hasil akhirnya: satu alamat web (mis. `https://warung-app.onrender.com`) yang menyala terus.
Di laptop toko cukup dibuka lewat Chrome, tanpa menjalankan apa pun.

```
Supabase (database + foto barang)  <--  Render (React + Laravel, 1 web)  <--  laptop toko (Chrome)
```

| Bagian | Layanan | Biaya |
| --- | --- | --- |
| Database & foto barang | Supabase, paket Free, region Singapore | gratis |
| Web (frontend + backend) | Render, paket Free, region Singapore | gratis |
| Penjaga supaya tidak tidur | UptimeRobot | gratis |

File yang dipakai: `Dockerfile`, `docker/start.sh`, `render.yaml`, `backend/database/sql/skema_lengkap.sql`.

---

## 1. Supabase: database

1. Buat project baru di [supabase.com/dashboard](https://supabase.com/dashboard), region **Southeast Asia (Singapore)**.
   Simpan **Database Password**.
2. **SQL Editor** → New query → tempel seluruh isi `backend/database/sql/skema_lengkap.sql` → **Run**.
   Ini membuat semua tabel (sudah termasuk update 001–005), data awal (kategori, jenis kas,
   profil toko, lokasi), dan menyalakan RLS di semua tabel.
3. Catat koneksi **Session pooler**: tombol **Connect** di atas dashboard → **Session pooler**.
   - Host: `aws-0-ap-southeast-1.pooler.supabase.com` (ikuti yang tertulis di dashboard)
   - User: `postgres.<project-ref>`
   - Port: `5432`

   Jangan pakai host `db.<project-ref>.supabase.co`: alamat itu hanya IPv6, sedangkan Render IPv4.

## 2. Supabase: tempat foto barang

Disk server Render gratis dihapus setiap deploy, jadi foto barang disimpan di Supabase Storage.

1. **Storage** → **New bucket** → nama `product-images`, **Public bucket: mati** (foto dikirim lewat Laravel).
2. **Storage** → **S3 Configuration** (atau Settings → S3 Connection):
   - catat **Endpoint**, mis. `https://<project-ref>.storage.supabase.co/storage/v1/s3`
   - **New access key** → catat **Access key ID** dan **Secret access key** (secret hanya tampil sekali).

## 3. Akun awal

Password akun di `DatabaseSeeder.php` ikut terlihat di GitHub, jadi **jangan dipakai di web online**.
Buat akun admin & kasir dengan password baru:

1. Di laptop, buat hash password (ulangi untuk tiap akun):
   ```bash
   php -r "echo password_hash('PASSWORD-BARU', PASSWORD_BCRYPT, ['cost' => 12]), PHP_EOL;"
   ```
2. Supabase → **SQL Editor** → jalankan (ganti hash dan email):
   ```sql
   INSERT INTO users (name, email, password, role, is_active, created_at, updated_at) VALUES
     ('Admin', 'admin@contoh.id', '<hash admin>', 'admin', true, now(), now()),
     ('Kasir', 'kasir@contoh.id', '<hash kasir>', 'kasir', true, now(), now());
   ```

Simpan file SQL berisi hash di luar repo. Admin diminta memasang 2FA (scan QR) saat login pertama.

## 4. Render: web

1. Daftar di [render.com](https://render.com) dengan akun GitHub.
   Render hanya bisa membaca repo yang diizinkan oleh **pemilik** repo. Kalau repo milik teman,
   **fork** dulu ke akun sendiri (tombol Fork di GitHub), lalu deploy dari fork.
   Update dari tim diambil dengan tombol **Sync fork** di GitHub; Render otomatis deploy ulang.
2. **New** → **Blueprint** → pilih repo → Render membaca `render.yaml` (paket Free, Singapore).
3. Isi variabel yang diminta:

   | Variabel | Isi |
   | --- | --- |
   | `APP_KEY` | jalankan `php artisan key:generate --show` di laptop, salin hasilnya (`base64:...`) |
   | `APP_URL` | alamat web dari Render, mis. `https://warung-app.onrender.com` (bisa diisi setelah service jadi, lalu deploy ulang) |
   | `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD` | dari langkah 1 (Session pooler) |
   | `SUPABASE_S3_ENDPOINT`, `SUPABASE_S3_KEY`, `SUPABASE_S3_SECRET` | dari langkah 2 (Endpoint, Access key ID, Secret access key) |
   | `GROQ_API_KEY` | kunci Groq untuk chatbot |

4. Tunggu build selesai (pertama kali ±5–10 menit). Buka alamatnya → halaman login.

## 5. UptimeRobot: supaya tidak tidur

Render Free tidur setelah ±15 menit tanpa pengunjung (bangun lagi ±1 menit).

1. Daftar di [uptimerobot.com](https://uptimerobot.com) → **New monitor** → **HTTP(s)**.
2. URL: `https://<alamat-render>/up`, interval **5 menit**.

Sekaligus membuat database Supabase selalu terpakai, jadi project tidak di-pause.

## 6. Laptop toko

1. Klik kanan desktop → **New → Shortcut**, isi:
   `"C:\Program Files\Google\Chrome\Application\chrome.exe" --app=https://<alamat-render>`
   Nama: `Warung`. Hasilnya jendela seperti aplikasi (tanpa address bar).
2. Supaya terbuka otomatis saat laptop menyala: tekan `Win + R` → `shell:startup` → salin shortcut tadi ke folder itu.

---

## Catatan teknis

- `Dockerfile` membangun React lalu menyalin hasilnya ke `backend/public` (`index.html` → `app.html`).
  `routes/web.php` menyajikan `app.html` untuk semua alamat selain `/api`, `/sanctum`, `/up`.
  Saat development lokal tidak ada `app.html`, jadi alur `npm run dev` + `php artisan serve` tidak berubah.
- Foto barang memakai disk dari `PRODUCT_IMAGE_DISK` (lokal: `local`, online: `supabase`).
  Kunci Storage memakai nama `SUPABASE_S3_*`, **bukan** `AWS_*`: di Vercel variabel `AWS_*` bisa
  terisi otomatis oleh platform, sehingga Storage gagal diakses.
- **`APP_KEY` harus sama** di semua tempat yang memakai database yang sama (laptop, Render, Vercel).
  Kunci 2FA admin dienkripsi dengan `APP_KEY`; kalau berbeda, verifikasi 2FA gagal dengan "Server Error".
- Sesi login disimpan di tabel `sessions` (`SESSION_DRIVER=database`), jadi tidak hilang saat server restart.
- `trustProxies` di `bootstrap/app.php` diperlukan karena HTTPS diputus di proxy Render.
