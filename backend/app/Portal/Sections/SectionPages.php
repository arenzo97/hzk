<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use App\Enums\PageTypesEnum;
use App\Integrations\Facebook\FacebookPosts;
use App\Models\FacebookPage;
use App\Models\Page;
use App\Models\PortalSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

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
                'embed',
                'facebookPage',
            ])
            ->get()
            ->values();
    }

    /**
     * Live entries of a collection, newest first: the same rule as the website's entry list.
     *
     * @return Collection<int, Page>
     */
    public function latestPosts(Page $collection, int $limit = 12): Collection
    {
        return $collection->entries()
            ->live()
            ->with(['banner', 'author:id,first_name,last_name'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The website's Facebook feed for a page. Empty when there is no Facebook page or the
     * service fails; the card then just omits the section.
     *
     * @return array<int, array{id: string, message: ?string, created_at: string, url: string, image: ?string}>
     */
    public function facebookPostsFor(Page $page): array
    {
        if (! $page->facebook_page_id || ! $page->facebookPage) {
            return [];
        }

        try {
            return collect(app(FacebookPosts::class)->for($page->facebookPage))
                ->filter(fn (array $post) => FacebookPage::safeUrl($post['url'] ?? null) !== null)
                ->map(fn (array $post) => [...$post, 'image' => FacebookPage::safeUrl($post['image'] ?? null)])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A post the member may open: a live entry of a visible, linked collection page of this section.
     */
    public function findPost(PortalSection $section, int $postId): Page
    {
        return Page::query()
            ->live()
            ->whereKey($postId)
            ->whereIn('parent_id', $section->pages()
                ->live()
                ->whereNull('pages.parent_id')
                ->where('pages.type', PageTypesEnum::COLLECTION)
                ->select('pages.id'))
            ->with(['banner', 'author:id,first_name,last_name', 'assets' => fn (BelongsToMany $query) => $query->orderBy('asset_page.id')])
            ->first() ?? abort(404);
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
        $clean = Str::sanitizeHtml((string) $page->content);

        return preg_replace_callback(
            '/(\bhref\s*=\s*)(["\'])(\/(?!\/)(?:(?!\2).)*)\2/is',
            fn (array $m) => $m[1].$m[2].e($this->absoluteUrl(html_entity_decode($m[3]))).$m[2],
            $clean,
        ) ?? $clean;
    }

    /**
     * The page's embed, reduced to https iframes with a few safe attributes. Everything else
     * (scripts, other elements, handlers, non-https sources) is dropped.
     */
    public function embedHtml(Page $page): string
    {
        $code = (string) $page->embed?->code;

        if (trim($code) === '') {
            return '';
        }

        $allowed = ['src', 'title', 'width', 'height', 'allow', 'allowfullscreen', 'loading', 'referrerpolicy', 'frameborder'];
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body>'.$code.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $out = '';
        foreach ($dom->getElementsByTagName('iframe') as $iframe) {
            if (! preg_match('#^https://[^\s/]#i', trim($iframe->getAttribute('src')))) {
                continue;
            }

            $attributes = '';
            foreach ($iframe->attributes as $attribute) {
                if (in_array(strtolower($attribute->name), $allowed, true)) {
                    $attributes .= ' '.strtolower($attribute->name).'="'.e(trim($attribute->value)).'"';
                }
            }
            $out .= '<iframe'.$attributes.'></iframe>';
        }

        return $out;
    }
}
