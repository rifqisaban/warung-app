<?php

use Illuminate\Support\Facades\Route;

/*
 * Tampilan React (SPA). Saat online, hasil build frontend disalin ke public/ dengan
 * index.html diganti nama menjadi app.html (lihat Dockerfile). Semua alamat halaman
 * (/login, /admin/stok, ...) dijawab dengan app.html, lalu React Router yang memilih halaman.
 * Alamat API (/api/*), Sanctum (/sanctum/*), dan health check (/up) tidak ikut.
 * File /assets/* yang tidak ada (versi lama setelah deploy) dijawab 404, bukan app.html.
 *
 * app.html dikirim tanpa Last-Modified/ETag dan dengan no-store: tanggal file di container selalu
 * sama (2018), jadi browser dulu dijawab "304 tidak berubah" dan terus memakai app.html lama
 * yang menunjuk ke JS lama -> layar putih setelah deploy.
 *
 * Saat development lokal app.html tidak ada (frontend jalan di Vite :5173), jadi tetap welcome.
 */
Route::get('/{path?}', function () {
    $spa = public_path('app.html');

    return is_file($spa)
        ? response(file_get_contents($spa), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store'])
        : view('welcome');
})->where('path', '^(?!api(/|$)|sanctum(/|$)|up$|assets/).*$');
