<?php

use App\Http\Controllers\Api\PageController;
use App\Http\Controllers\Api\Pages\EntryController;
use App\Http\Controllers\Api\Pages\FacebookPostController;
use App\Http\Controllers\Api\Pages\FeaturedLinkController;
use App\Http\Controllers\Api\RedirectController;
use App\Http\Controllers\Api\SiteSettingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/pages', [PageController::class, 'index']);
Route::get('/pages/{slug}', [PageController::class, 'show']);

Route::get('/pages/{id}/featured', [FeaturedLinkController::class, 'index']);

Route::get('/pages/{slug}/facebook-posts', [FacebookPostController::class, 'index']);

Route::get('/pages/{slug}/entries', [EntryController::class, 'index']);
Route::get('/pages/{slug}/entries/{entry}', [EntryController::class, 'show']);

Route::get('/redirects/resolve', [RedirectController::class, 'resolve']);

Route::get('/settings', [SiteSettingController::class, 'show']);
