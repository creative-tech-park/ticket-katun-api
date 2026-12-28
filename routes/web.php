<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;


Route::get('/', fn () => redirect()->away(config('ticketkatun.frontend_url')));
Route::middleware('throttle:6,1')->group(function () {
    Route::get('/storage', function () {
        Artisan::call('storage:link');

        return response()->json(['message' => 'Storage linked successfully']);
    });

    Route::get('/clear', function () {
        foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear', 'clear-compiled'] as $command) {
            Artisan::call($command);
        }

        return response()->json(['message' => 'Cache optimized & cleared successfully']);
    });
});
