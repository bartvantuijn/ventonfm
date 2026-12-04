<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\ListeningHistoryController;
use App\Http\Controllers\SpotifyController;
use Illuminate\Support\Facades\Route;

Route::get('/', DashboardController::class)->name('dashboard');
Route::get('/discover', [DiscoveryController::class, 'index'])->name('discovery');
Route::post('/discover/refresh', [DiscoveryController::class, 'refresh'])->name('discovery.refresh');
Route::get('/discover/play', [DiscoveryController::class, 'play'])->name('discovery.play');
Route::get('/history', [ListeningHistoryController::class, 'index'])->name('history');
Route::post('/history', [ListeningHistoryController::class, 'store'])->name('history.store');
Route::get('/likes', [DiscoveryController::class, 'likes'])->name('likes');
Route::post('/feedback', [DiscoveryController::class, 'feedback'])->name('feedback');
Route::get('/spotify/connect', [SpotifyController::class, 'connect'])->name('spotify.connect');
Route::get('/spotify/callback', [SpotifyController::class, 'callback'])->name('spotify.callback');
Route::delete('/spotify/disconnect', [SpotifyController::class, 'disconnect'])->name('spotify.disconnect');
