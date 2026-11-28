<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Page;

class PageController extends Controller
{
    public function index()
    {
        return Page::topLevel()
            ->live()
            ->with('author:id,first_name,last_name') // Include author info
            ->with(['assets', 'banner'])
            ->orderBy('sort')
            ->get();
    }

    public function show(string $slug)
    {
        return Page::topLevel()
            ->live()
            ->where('slug', $slug)
            ->with('author:id,first_name,last_name')
            ->with(['assets', 'banner'])
            ->firstOrFail();
    }
}
