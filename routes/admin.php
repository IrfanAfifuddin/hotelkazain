<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingExtensionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RoomController;
use Illuminate\Support\Facades\Route;

// Middleware untuk memastikan hanya Admin yang bisa akses
Route::middleware(['auth', 'role:Admin', 'prevent-back-history'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('admin.dashboard');

    // Manajemen Pemesanan (Menggunakan prefix 'admin' agar unik)
    Route::get('/pemesanan', [BookingController::class, 'index'])->name('admin.pemesanan.index');
    Route::get('/pemesanan/create', [BookingController::class, 'create'])->name('admin.pemesanan.create');
    Route::get('/pemesanan/kamar-tersedia', [BookingController::class, 'availableRooms'])->name('admin.pemesanan.available-rooms');
    Route::post('/pemesanan', [BookingController::class, 'store'])->name('admin.pemesanan.store');
    Route::get('/pemesanan/{booking}/payment', [PaymentController::class, 'show'])->name('admin.pemesanan.payment.show');
    Route::post('/pemesanan/{booking}/payment', [PaymentController::class, 'createSnapTransaction'])->name('admin.pemesanan.payment.create');
    Route::get('/pemesanan/{booking}/edit', [BookingController::class, 'edit'])->name('admin.pemesanan.edit');
    Route::put('/pemesanan/{booking}', [BookingController::class, 'update'])->name('admin.pemesanan.update');
    Route::delete('/pemesanan/{booking}', [BookingController::class, 'destroy'])->name('admin.pemesanan.destroy');
    Route::patch('/pemesanan/{booking}/refund-selesai', [BookingController::class, 'completeRefund'])->name('admin.pemesanan.refund-completed');
    Route::get('/pemesanan/{booking}/extend', [BookingExtensionController::class, 'create'])->name('admin.pemesanan.extend.create');
    Route::post('/pemesanan/{booking}/extend', [BookingExtensionController::class, 'store'])->name('admin.pemesanan.extend.store');

    // Manajemen Status Kamar
    Route::get('/status-kamar', [RoomController::class, 'index'])->name('admin.status-kamar.index');
    Route::patch('/status-kamar/{room}', [RoomController::class, 'updateStatus'])->name('admin.status-kamar.update');
    Route::post('/status-kamar/{room}/extend', [RoomController::class, 'extend'])->name('admin.status-kamar.extend');

    // Laporan & Akun
    Route::get('/laporan-penjualan', [ReportController::class, 'index'])
        ->name('admin.reports.index');
    Route::get('/laporan-penjualan/export', [ReportController::class, 'export'])
        ->name('admin.reports.export');

    // Menampilkan halaman kelola akun
    Route::get('/kelola-akun', [UserController::class, 'index'])
        ->name('admin.users.index');

    // Menambahkan akun resepsionis
    Route::post('/kelola-akun', [UserController::class, 'store'])
        ->name('admin.users.store');

    // Memperbarui akun resepsionis
    Route::put('/kelola-akun/{user}', [UserController::class, 'update'])
        ->name('admin.users.update');

    // Menghapus akun resepsionis
    Route::delete('/kelola-akun/{user}', [UserController::class, 'destroy'])
        ->name('admin.users.destroy');

});
