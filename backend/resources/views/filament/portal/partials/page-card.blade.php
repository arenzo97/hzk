@php
    $isFeature = $page->type === \App\Enums\PageTypesEnum::FEATURE;
    $fullPageOnly = $page->isCollection() || $page->embed_id || $page->facebook_page_id;
    $siteUrl = $this->websiteUrl($page);
@endphp

<article class="portal-page-card">
    @if ($page->banner?->url)
        <img class="portal-page-card__banner" src="{{ $page->banner->url }}" alt="{{ $page->banner->alt_text ?? '' }}" loading="lazy">
    @endif

    <div class="portal-page-card__body">
        <h2 class="portal-page-card__title">{{ $page->title }}</h2>

        @if (filled($page->content))
            <div class="fi-prose portal-page-card__content">{!! app(\App\Portal\Sections\SectionPages::class)->contentHtml($page) !!}</div>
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
                        <a href="{{ app(\App\Portal\Sections\SectionPages::class)->absoluteUrl($link->url) }}">
                            @if ($link->icon_svg)
                                <span class="portal-page-card__icon" aria-hidden="true">{!! $link->icon_svg !!}</span>
                            @endif
                            {{ $link->label }}
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($fullPageOnly)
            <p class="portal-page-card__full">
                <a href="{{ $siteUrl }}" target="_blank" rel="noopener noreferrer">See the full page on the website</a>
            </p>
        @endif
    </div>

    <footer class="portal-page-card__footer">
        <a href="{{ $siteUrl }}" target="_blank" rel="noopener noreferrer">View on website <span aria-hidden="true">↗</span></a>
    </footer>
</article>
