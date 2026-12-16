<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

use App\Http\Controllers\GoogleAuthController;

// Integración con Google Drive (OAuth). Ver docs/GOOGLE_DRIVE.md.
Route::get('/integrations/google/connect', [GoogleAuthController::class, 'connect'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('google.connect');

Route::get('/integrations/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('google.callback');
