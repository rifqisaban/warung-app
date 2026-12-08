# Image untuk menjalankan Warung secara online (Render). Frontend React dan backend Laravel
# digabung jadi satu web: Laravel melayani /api, dan halaman React untuk alamat lainnya.

# ---- Tahap 1: build tampilan React ----
FROM node:22-alpine AS frontend
WORKDIR /app/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

# ---- Tahap 2: Laravel + Apache ----
FROM php:8.4-apache

# Ekstensi PHP yang dipakai app: Postgres (Supabase), gd (gambar/PDF/Excel), zip & intl (Excel), bcmath, opcache
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql gd zip intl bcmath opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Pengaturan PHP produksi. Foto barang maksimal 2 MB, jadi batas unggah diberi ruang.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'upload_max_filesize=8M' \
        'post_max_size=10M' \
        'memory_limit=256M' \
        'opcache.enable=1' \
        'opcache.memory_consumption=128' \
        'opcache.validate_timestamps=0' \
        > "$PHP_INI_DIR/conf.d/warung.ini"

# Apache: folder web = public/ milik Laravel, .htaccess aktif (rewrite ke index.php)
RUN sed -ri 's!DocumentRoot /var/www/html!DocumentRoot /var/www/html/public!' /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' \
        '<Directory /var/www/html/public>' \
        '    AllowOverride All' \
        '    Require all granted' \
        '</Directory>' \
        > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel \
    && a2enmod rewrite headers

WORKDIR /var/www/html

# Library PHP dulu (lapisan ini di-cache selama composer.lock tidak berubah)
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

COPY backend/ ./
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi

# Hasil build React masuk ke public/. index.html diganti nama jadi app.html supaya tidak
# bentrok dengan index.php Laravel; routes/web.php yang menyajikannya.
COPY --from=frontend /app/frontend/dist/ ./public/
RUN mv public/index.html public/app.html \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/start.sh /usr/local/bin/start-warung
RUN chmod +x /usr/local/bin/start-warung

CMD ["start-warung"]
