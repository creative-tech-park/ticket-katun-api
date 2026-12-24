<?php

use Illuminate\Support\Facades\Route;

// The API host serves no pages. Send humans to the public site.
Route::get('/', fn () => redirect()->away(config('ticketkatun.frontend_url')));
Route::get('/storage', function () {
    \Illuminate\Support\Facades\Artisan::call('storage:link');
    return response()->json(['message' => 'Storage linked successfully']);
});

Route::get('/clear', function () {
    \Illuminate\Support\Facades\Artisan::call('optimize:clear');
    return response()->json(['message' => 'Cache optimized & cleared successfully']);
});