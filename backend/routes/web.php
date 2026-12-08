<?php

use Illuminate\Support\Facades\Route;

/*
 * Tampilan React (SPA). Saat online, hasil build frontend disalin ke public/ dengan
 * index.html diganti nama menjadi app.html (lihat Dockerfile). Semua alamat halaman
 * (/login, /admin/stok, ...) dijawab dengan app.html, lalu React Router yang memilih halaman.
 * Alamat API (/api/*), Sanctum (/sanctum/*), dan health check (/up) tidak ikut.
 *
 * Saat development lokal app.html tidak ada (frontend jalan di Vite :5173), jadi tetap welcome.
 */
Route::get('/{path?}', function () {
    $spa = public_path('app.html');

    return is_file($spa)
        ? response()->file($spa, ['Cache-Control' => 'no-cache'])
        : view('welcome');
})->where('path', '^(?!api(/|$)|sanctum(/|$)|up$).*$');
