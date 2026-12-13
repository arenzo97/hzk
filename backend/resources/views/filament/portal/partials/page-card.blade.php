@php
    $isFeature = $page->type === \App\Enums\PageTypesEnum::FEATURE;
    $sections = app(\App\Portal\Sections\SectionPages::class);
    $facebookPosts = $page->facebookPage ? $this->facebookPostsOf($page) : [];
    $posts = $page->isCollection() ? $this->postsOf($page) : collect();
@endphp

<article class="portal-page-card">
    @if ($page->banner?->url)
        <img class="portal-page-card__banner" src="{{ $page->banner->url }}" alt="{{ $page->banner->alt_text ?? '' }}" loading="lazy">
    @endif

    <div class="portal-page-card__body">
        <h2 class="portal-page-card__title">{{ $page->title }}</h2>

        @if (filled($page->content))
            <div class="fi-prose portal-page-card__content">{!! $sections->contentHtml($page) !!}</div>
        @endif

        @php($embedHtml = $sections->embedHtml($page))
        @if ($embedHtml !== '')
            <div class="portal-page-card__embed">{!! $embedHtml !!}</div>
        @endif

        @if ($facebookPosts !== [])
            <section class="portal-page-card__facebook">
                <h3 class="portal-page-card__subtitle">{{ filled($page->facebook_heading) ? trim($page->facebook_heading) : 'Latest from '.$page->facebookPage->displayLabel() }}</h3>
                <ul class="portal-page-card__list portal-fbposts">
                    @foreach ($facebookPosts as $post)
                        <li class="portal-fbpost">
                            @if ($post['image'])
                                <img src="{{ $post['image'] }}" alt="" loading="lazy">
                            @endif
                            <time datetime="{{ $post['created_at'] }}">{{ \Illuminate\Support\Carbon::parse($post['created_at'])->format('j F Y') }}</time>
                            @if ($post['message'])
                                <p>{{ \Illuminate\Support\Str::limit(trim($post['message']), 280) }}</p>
                            @endif
                            @if (str_starts_with(strtolower((string) $post['url']), 'https://'))
                                <a href="{{ $post['url'] }}" target="_blank" rel="noopener noreferrer">View on Facebook</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($page->assets->isNotEmpty())
            <ul class="portal-page-card__list">
                @foreach ($page->assets as $asset)
                    <li>
                        <a href="{{ $asset->url }}" download>{{ $asset->title ?: $asset->original_name }}</a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($isFeature && $page->featuredLinks->isNotEmpty())
            <ul class="portal-page-card__list portal-page-card__featured">
                @foreach ($page->featuredLinks as $link)
                    <li>
                        <a href="{{ $sections->absoluteUrl($link->url) }}">
                            @if ($link->icon_svg)
                                <span class="portal-page-card__icon" aria-hidden="true">{!! $link->icon_svg !!}</span>
                            @endif
                            {{ $link->label }}
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($page->isCollection())
            @if ($posts->isNotEmpty())
                <ul class="portal-page-card__list portal-posts portal-posts--grid">
                    @foreach ($posts as $post)
                        <li class="portal-posts__item" data-portal-post wire:key="post-{{ $post->id }}">
                            <button type="button" class="portal-posts__button" wire:click="mountAction('openPost', { post: {{ $post->id }} })">
                                @if ($post->banner?->url)
                                    <img src="{{ $post->banner->url }}" alt="" loading="lazy">
                                @elseif ($post->image)
                                    <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($post->image) }}" alt="" loading="lazy">
                                @endif
                                <span class="portal-posts__text">
                                    @if ($post->published_at)
                                        <time datetime="{{ $post->published_at->toIso8601String() }}">{{ $post->published_at->format('j F Y') }}</time>
                                    @endif
                                    <strong>{{ $post->title }}</strong>
                                    @php($excerpt = filled($post->excerpt) ? $post->excerpt : \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish(strip_tags(str_replace('<', ' <', (string) $post->content))), 160))
                                    @if (filled($excerpt))
                                        <span>{{ $excerpt }}</span>
                                    @endif
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="portal-page-card__empty">Nothing has been posted here yet.</p>
            @endif
        @endif
    </div>
</article>
