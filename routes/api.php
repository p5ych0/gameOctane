<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use P5ych0\GameOctane\Http\Accounts;
use P5ych0\GameOctane\Http\Commands;
use P5ych0\GameOctane\Http\Views;

Route::get('/health', [Views::class, 'health']);
Route::get('/me', [Accounts::class, 'me']);
Route::get('/history/{player}/{kind}', [Accounts::class, 'history']);
Route::post('/withdrawals', [Accounts::class, 'withdraw']);
Route::get('/items', [Views::class, 'listings']);
Route::get('/items/{id}', [Views::class, 'item']);
Route::get('/rooms/{id}', [Views::class, 'room']);
Route::post('/commands', [Commands::class, 'execute']);
