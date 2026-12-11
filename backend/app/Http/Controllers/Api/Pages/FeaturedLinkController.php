<?php

namespace App\Http\Controllers\Api\Pages;

use App\Http\Controllers\Controller;
use App\Models\Page;

class FeaturedLinkController extends Controller
{
    public function index(string $pageId)
    {
        return Page::findOrFail($pageId)->featuredLinks;
    }
}
