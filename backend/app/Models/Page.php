<?php

namespace App\Models;

use App\Enums\PageTypesEnum;
use App\Integrations\Facebook\FacebookIntegration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Page extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'parent_id',
        'title',
        'type',
        'user_id',
        'sort',
        'slug',
        'content',
        'excerpt',
        'image',
        'banner_asset_id',
        'embed_id',
        'facebook_page_id',
        'facebook_heading',
        'homepage',
        'nav_show',
        'published',
        'published_at',
    ];

    protected $hidden = ['facebookPage'];

    protected $casts = [
        'type' => PageTypesEnum::class,
        'homepage' => 'boolean',
        'nav_show' => 'boolean',
        'published' => 'boolean',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function ($page) {
            if (is_null($page->sort)) {
                $page->sort = Page::max('sort') + 1;
            }
        });

        static::saving(function (Page $page) {
            if ($page->parent_id) {
                $page->guardEntryHierarchy();
                $page->homepage = false;
            }

            if ($page->isDirty('type') && ! $page->isCollection() && $page->hasEntries()) {
                throw new LogicException('A collection page with entries must stay a collection.');
            }

            if ($page->published && is_null($page->published_at)) {
                $page->published_at = now();
            }

            if ($page->homepage) {

                Page::where('homepage', true)
                    ->where('id', '!=', $page->id)
                    ->update(['homepage' => false]);
            }
        });

        static::deleting(function (Page $page) {
            if ($page->hasEntries()) {
                throw new LogicException("Page [{$page->id}] still has entries; move or delete them first.");
            }
        });
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Files and media attached to the page.
     *
     * No ordering here: Filament's Select reuses this relationship to validate choices
     * without the pivot join, and selecting asset_page.id there nulls out assets.id,
     * so every attachment was rejected on save. Order where it's read instead.
     */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class)
            ->withTimestamps();
    }

    /**
     * Banner for this page; overrides the site banner from Site settings.
     */
    public function banner(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'banner_asset_id');
    }

    /**
     * Embed (video, map, form...) shown below the page content.
     */
    public function embed(): BelongsTo
    {
        return $this->belongsTo(Embed::class);
    }

    /**
     * Facebook Page whose posts are shown below the page content.
     */
    public function facebookPage(): BelongsTo
    {
        return $this->belongsTo(FacebookPage::class);
    }

    /**
     * Public {id, label, link} of the chosen Facebook Page, or null when there is none, feeds
     * are off or the Page is unavailable. The integration is only checked for pages that
     * have one, so other pages cost no query.
     *
     * @return array{id: int, label: string, link: ?string}|null
     */
    public function facebookPageSummary(): ?array
    {
        $page = $this->facebook_page_id ? $this->facebookPage : null;

        return $page && $page->isAvailable() && app(FacebookIntegration::class)->isOn()
            ? $page->toPublic()
            : null;
    }

    /**
     * Added here rather than as an accessor: facebook_page would shadow the facebookPage relation.
     */
    public function attributesToArray(): array
    {
        return [...parent::attributesToArray(), 'facebook_page' => $this->facebookPageSummary()];
    }

    public function portalSections(): BelongsToMany
    {
        return $this->belongsToMany(PortalSection::class, 'portal_section_page')
            ->withPivot('sort')
            ->withTimestamps();
    }

    public function featuredLinks(): HasMany
    {
        return $this->hasMany(FeaturedLink::class, 'page_id')
            ->orderBy('sort')
            ->orderBy('id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Page::class, 'parent_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Page::class, 'parent_id');
    }

    public function isCollection(): bool
    {
        return $this->type === PageTypesEnum::COLLECTION;
    }

    public function hasEntries(): bool
    {
        return $this->exists && $this->entries()->exists();
    }

    /**
     * Public URL path on the frontend, e.g. "/about" or "/articles/my-post".
     */
    public function path(): string
    {
        return $this->parent
            ? '/'.$this->parent->slug.'/'.$this->slug
            : '/'.$this->slug;
    }

    /**
     * Whether any page (top-level or entry) is served at the given frontend path.
     */
    public static function pathExists(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/'))));

        return match (count($segments)) {
            1 => static::topLevel()->where('slug', $segments[0])->exists(),
            2 => static::where('slug', $segments[1])
                ->whereHas('parent', fn (Builder $query) => $query->where('slug', $segments[0]))
                ->exists(),
            default => false,
        };
    }

    public function scopeTopLevel(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    /**
     * Published and not scheduled for the future.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('published', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('published_at')
                ->orWhere('published_at', '<=', now()));
    }

    /**
     * Entries live one level deep, under a collection page.
     */
    protected function guardEntryHierarchy(): void
    {
        $parent = Page::find($this->parent_id);

        if (! $parent || $parent->is($this) || $parent->parent_id || ! $parent->isCollection()) {
            throw new LogicException('An entry\'s parent must be a top-level collection page.');
        }

        if ($this->hasEntries()) {
            throw new LogicException('A page with its own entries cannot become an entry.');
        }
    }
}
