<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

// The API host serves no pages. Send humans to the public site.
Route::get('/', fn () => redirect()->away(config('ticketkatun.frontend_url')));

// Hosting without SSH: open these after an upload. Anyone can open them, so they must stay harmless.
Route::middleware('throttle:6,1')->group(function () {
    Route::get('/storage', function () {
        Artisan::call('storage:link');

        return response()->json(['message' => 'Storage linked successfully']);
    });

    // Not optimize:clear: that also empties the application cache, which holds the login lockouts,
    // OTP and scan rate limits, running refund locks and "reminder already sent" marks.
    Route::get('/clear', function () {
        foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear', 'clear-compiled'] as $command) {
            Artisan::call($command);
        }

        return response()->json(['message' => 'Cache optimized & cleared successfully']);
    });
});
