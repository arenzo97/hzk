<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use App\Models\Page;
use App\Models\PortalSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SectionPages
{
    /** @return Collection<int, array{title: string, url: string}> */
    public function visibleFor(PortalSection $section): Collection
    {
        return $section->pages()
            ->live()
            ->whereNull('pages.parent_id')
            ->get()
            ->map(fn (Page $page) => ['title' => $page->title, 'url' => $this->urlFor($page)])
            ->values();
    }

    /** @return Builder<Page> */
    public function linkableQuery(): Builder
    {
        return Page::query()->live()->whereNull('parent_id');
    }

    public function urlFor(Page $page): string
    {
        $path = $page->homepage ? '/' : $page->path();

        return rtrim((string) config('portal.site_url'), '/').$path;
    }
}
