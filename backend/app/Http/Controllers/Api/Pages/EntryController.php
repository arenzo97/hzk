<?php

namespace App\Http\Controllers\Api\Pages;

use App\Enums\PageTypesEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\CollectionEntryResource;
use App\Models\Page;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EntryController extends Controller
{
    public const PER_PAGE = 12;

    /**
     * GET /api/pages/{slug}/entries?page=N
     */
    public function index(string $slug): AnonymousResourceCollection
    {
        $entries = $this->collection($slug)
            ->entries()
            ->live()
            ->with(['author:id,first_name,last_name', 'parent:id,slug'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return CollectionEntryResource::collection($entries);
    }

    /**
     * GET /api/pages/{slug}/entries/{entry}
     */
    public function show(string $slug, string $entry): CollectionEntryResource
    {
        $page = $this->collection($slug)
            ->entries()
            ->live()
            ->where('slug', $entry)
            ->with(['author:id,first_name,last_name', 'parent:id,slug'])
            ->firstOrFail();

        return CollectionEntryResource::make($page)->withContent();
    }

    protected function collection(string $slug): Page
    {
        return Page::topLevel()
            ->live()
            ->where('type', PageTypesEnum::COLLECTION)
            ->where('slug', $slug)
            ->firstOrFail();
    }
}
