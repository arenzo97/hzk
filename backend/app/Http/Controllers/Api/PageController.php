<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Page;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PageController extends Controller
{
    public function index()
    {
        return Page::topLevel()
            ->live()
            ->with('author:id,first_name,last_name') // Include author info
            ->with(['assets' => $this->inAttachedOrder(...), 'banner', 'embed', 'facebookPage'])
            ->orderBy('sort')
            ->get();
    }

    public function show(string $slug)
    {
        return Page::topLevel()
            ->live()
            ->where('slug', $slug)
            ->with('author:id,first_name,last_name')
            ->with(['assets' => $this->inAttachedOrder(...), 'banner', 'embed', 'facebookPage'])
            ->firstOrFail();
    }

    /**
     * Attachments in the order they were added to the page.
     */
    protected function inAttachedOrder(BelongsToMany $query): void
    {
        $query->orderBy('asset_page.id');
    }
}
