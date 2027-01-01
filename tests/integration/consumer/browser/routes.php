<?php

declare(strict_types=1);

use App\Http\Controllers\FixtureController;
use Illuminate\Support\Facades\Route;

Route::view('/q1c/login', 'q1c-login')->name('login');
Route::post('/q1c/login', [FixtureController::class, 'login']);
$guard = config('moontrail.ui_adapter') === 'moonshine' ? 'moonshine' : 'web';
Route::middleware('auth:' . $guard)->prefix('q1c')->group(static function (): void {
    Route::view('/ui', 'q1c-ui');
    Route::post('/render-recheck', [FixtureController::class, 'renderRecheck']);
    Route::get('/timeline/{id}', [FixtureController::class, 'timeline']);
    Route::get('/state', [FixtureController::class, 'state']);
    Route::post('/flag', [FixtureController::class, 'flag']);
    Route::post('/mutate', [FixtureController::class, 'mutate']);
    Route::post('/headless/{action}', [FixtureController::class, 'headless']);
});
