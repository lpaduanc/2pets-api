<?php

use App\Http\Controllers\ProfessionalShareController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Link que o profissional divulga (WhatsApp, Instagram, QR code). Robô de prévia não roda
// JavaScript, então o app do tutor (SPA) mostrava sempre o nome genérico do 2pets; esta página
// responde com nome e foto e leva a pessoa ao perfil. Sem o grupo `web`: não precisa de sessão.
Route::get('/p/{id}', ProfessionalShareController::class)
    ->whereNumber('id')
    ->withoutMiddleware('web')
    ->middleware('throttle:120,1')
    ->name('professional.share');
