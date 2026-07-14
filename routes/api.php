<?php

use App\Http\Controllers\Api\DailyRouteController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/register', [App\Http\Controllers\Api\AuthController::class, 'register']);
Route::post('/login', [App\Http\Controllers\Api\AuthController::class, 'login']);
Route::post('/logout', [App\Http\Controllers\Api\AuthController::class, 'logout'])->middleware('auth:sanctum');
Route::get('/me', [App\Http\Controllers\Api\AuthController::class, 'me'])->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/daily-routes/start-day', [DailyRouteController::class, 'startDay']);
    Route::post('/daily-routes/update-position', [DailyRouteController::class, 'updatePosition']);
    Route::get('/daily-routes/{operationDate}/route', [DailyRouteController::class, 'currentRoute']);
    Route::post('/daily-routes/complete-stop', [DailyRouteController::class, 'completeStop']);
});
