@php($sections = app(\App\Portal\Sections\SectionPages::class))

<article class="portal-post">
    @if ($post->banner?->url)
        <img class="portal-post__banner" src="{{ $post->banner->url }}" alt="{{ $post->banner->alt_text ?? '' }}">
    @elseif ($post->image)
        <img class="portal-post__banner" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($post->image) }}" alt="">
    @endif

    <p class="portal-post__meta">
        @if ($post->published_at)
            <time datetime="{{ $post->published_at->toIso8601String() }}">{{ $post->published_at->format('j F Y') }}</time>
        @endif
        @if ($post->author?->name)
            <span>by {{ $post->author->name }}</span>
        @endif
    </p>

    @if (filled($post->content))
        <div class="fi-prose portal-post__content">{!! $sections->contentHtml($post) !!}</div>
    @endif

    @if ($post->assets->isNotEmpty())
        <ul class="portal-page-card__list portal-post__attachments">
            @foreach ($post->assets as $asset)
                <li><a href="{{ $asset->url }}" download>{{ $asset->title ?: $asset->original_name }}</a></li>
            @endforeach
        </ul>
    @endif
</article>
