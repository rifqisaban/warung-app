#!/bin/sh
# Dijalankan setiap kali server Render menyala.
set -e

# Render memberi nomor port lewat variabel PORT (bawaan 10000). Apache disesuaikan.
PORT="${PORT:-10000}"
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Simpan konfigurasi, rute, dan tampilan dalam cache supaya lebih cepat.
# Dilakukan di sini (bukan saat build) karena isi .env baru tersedia saat server menyala.
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec apache2-foreground
