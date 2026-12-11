<?php

namespace App\Http\Controllers\Api\Pages;

use App\Http\Controllers\Controller;
use App\Integrations\Facebook\FacebookPosts;
use App\Models\FacebookPage;
use App\Models\Page;
use Illuminate\Http\JsonResponse;

class FacebookPostController extends Controller
{
    /**
     * GET /api/pages/{slug}/facebook-posts
     *
     * Posts is empty when feeds are off or the Page is unavailable; the frontend then
     * hides the section.
     */
    public function index(string $slug, FacebookPosts $posts): JsonResponse
    {
        $page = Page::topLevel()
            ->live()
            ->whereNotNull('facebook_page_id')
            ->where('slug', $slug)
            ->with('facebookPage')
            ->firstOrFail();

        $facebookPage = $page->facebookPage;

        // Post URLs come from Facebook too and become hrefs/srcs, so drop unsafe ones.
        $safe = collect($posts->for($facebookPage))
            ->filter(fn (array $post) => FacebookPage::safeUrl($post['url']) !== null)
            ->map(fn (array $post) => [...$post, 'image' => FacebookPage::safeUrl($post['image'])])
            ->values();

        $label = $facebookPage->displayLabel();

        return response()->json([
            'page' => [
                'label' => $label,
                'link' => FacebookPage::safeUrl($facebookPage->link),
                // The editor's own heading for this page, else the default wording.
                'heading' => filled($page->facebook_heading) ? trim($page->facebook_heading) : "Latest from {$label}",
            ],
            'posts' => $safe,
        ]);
    }
}
