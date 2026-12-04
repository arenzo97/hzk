<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The backend is served on its own admin domain (admin.hzk.test locally) and the
// Filament panel lives at its root. The public site is the Astro frontend.
// Bookmarks and old redirect URIs from when the panel lived under /admin still work.
Route::permanentRedirect('/admin', '/');
Route::get('/admin/{path}', function (Request $request, string $path) {
    $query = $request->getQueryString();

    return redirect('/'.ltrim($path, '/\\').($query ? '?'.$query : ''), 301);
})->where('path', '.*');
