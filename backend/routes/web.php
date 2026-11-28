<?php

use Illuminate\Support\Facades\Route;

// The backend is served on its own admin domain (admin.hzk.test locally), so send
// the root straight to the Filament panel. The public site is the Astro frontend.
Route::redirect('/', '/admin');
