<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use App\Models\Page;
use App\Models\PortalSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

class SectionPages
{
    /** @return Collection<int, Page> */
    public function visibleFor(PortalSection $section): Collection
    {
        return $section->pages()
            ->live()
            ->whereNull('pages.parent_id')
            ->with([
                'banner',
                'assets' => fn (BelongsToMany $query) => $query->orderBy('asset_page.id'),
                'featuredLinks',
            ])
            ->get()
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

    public function absoluteUrl(string $url): string
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return rtrim((string) config('portal.site_url'), '/').$url;
        }

        return $url;
    }

    /**
     * Page content with site-relative hrefs made absolute. A regex limited to href
     * attributes keeps every other byte untouched; DOMDocument would re-serialise
     * the whole HTML and can mangle encoding and markup.
     */
    public function contentHtml(Page $page): string
    {
        return (string) preg_replace_callback(
            '/(\bhref\s*=\s*)(["\'])(\/(?!\/)(?:(?!\2).)*)\2/is',
            fn (array $m) => $m[1].$m[2].e($this->absoluteUrl(html_entity_decode($m[3]))).$m[2],
            (string) $page->content,
        );
    }
}
