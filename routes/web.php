<?php

use App\Http\Controllers\Butchery\OrderController as ButcheryOrderController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\Purchasing\ReceiptController;
use App\Http\Controllers\Push\PushSubscriptionController;
use App\Http\Controllers\PwaManifestController;
use App\Http\Controllers\Sales\CashSessionController;
use App\Http\Controllers\Sales\CustomerController;
use App\Http\Controllers\Sales\FiscalDocumentController;
use App\Http\Controllers\Sales\PosController;
use App\Http\Controllers\Sales\SaleController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// C6 / BR-26: manifest e íconos PWA dinámicos con la marca configurada en CompanySettings.
Route::get('/manifest.webmanifest', [PwaManifestController::class, 'manifest'])->name('pwa.manifest');
Route::get('/pwa-icon/{variant}.png', [PwaManifestController::class, 'icon'])->name('pwa.icon');

Route::middleware('auth')->prefix('push')->name('push.')->group(function () {
    Route::post('/subscriptions', [PushSubscriptionController::class, 'store'])->name('subscriptions.store');
    Route::delete('/subscriptions', [PushSubscriptionController::class, 'destroy'])->name('subscriptions.destroy');
});

Route::middleware('auth')->prefix('notifications')->name('notifications.')->group(function () {
    Route::get('/', [NotificationController::class, 'index'])->name('index');
    Route::post('/read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
    Route::post('/{notification}/read', [NotificationController::class, 'markRead'])->name('read')->whereUuid('notification');
});

// M2/DEC-01: recepción con pesaje, PWA (Inertia). Comparte la sesión
// autenticada del panel; la PWA sin conexión completa es de M5.
Route::middleware('auth')->prefix('purchasing/receipts')->name('purchasing.receipts.')->group(function () {
    Route::get('/', [ReceiptController::class, 'index'])->name('index');
    Route::get('/{purchase}', [ReceiptController::class, 'show'])->name('show');
    Route::post('/{purchase}/confirm', [ReceiptController::class, 'confirm'])->name('confirm');
});

// BR-09 a BR-12: despiece, PWA (Inertia). Necesita conexión, igual que la
// recepción de M2 (BR-26 solo cubre ventas).
Route::middleware('auth')->prefix('butchery/orders')->name('butchery.orders.')->group(function () {
    Route::get('/', [ButcheryOrderController::class, 'index'])->name('index');
    Route::post('/', [ButcheryOrderController::class, 'store'])->name('store');
    Route::get('/{order}', [ButcheryOrderController::class, 'show'])->name('show');
    Route::patch('/{order}/lines/{line}', [ButcheryOrderController::class, 'updateWeight'])->name('lines.update');
    Route::post('/{order}/close', [ButcheryOrderController::class, 'close'])->name('close');
});

// M5 (BR-18 a BR-26): POS PWA sin conexión + factura manual + caja.
// C5 / W-7: el grupo completo va limitado por usuario (limitador `pos`), porque
// las respuestas distinguibles de la venta a crédito permiten probar credenciales ajenas.
Route::middleware(['auth', 'throttle:pos'])->prefix('pos')->name('pos.')->group(function () {
    Route::get('/', [PosController::class, 'index'])->name('index');
    Route::get('/bootstrap', [PosController::class, 'bootstrap'])->name('bootstrap');

    Route::post('/cash-sessions', [CashSessionController::class, 'store'])->name('cash-sessions.store');
    Route::get('/cash-sessions/current/summary', [CashSessionController::class, 'summary'])->name('cash-sessions.summary');
    Route::post('/cash-sessions/{cashSession}/close', [CashSessionController::class, 'close'])->name('cash-sessions.close');

    Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
    Route::post('/sales/sync', [SaleController::class, 'sync'])->name('sales.sync');
    Route::post('/sales/{sale}/fiscal-document', [FiscalDocumentController::class, 'store'])->name('sales.fiscal-document');

    Route::get('/customers/search', [CustomerController::class, 'search'])->name('customers.search');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::get('/customers/{customer}/receivables', [CustomerController::class, 'receivables'])->name('customers.receivables');
});
