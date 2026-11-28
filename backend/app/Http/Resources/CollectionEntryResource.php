<?php

namespace App\Http\Resources;

use App\Models\Page;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Public shape of a collection entry. Listings omit the full content.
 *
 * @mixin Page
 */
class CollectionEntryResource extends JsonResource
{
    protected bool $withContent = false;

    public function withContent(): static
    {
        $this->withContent = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'path' => $this->path(),
            'excerpt' => $this->excerpt,
            'image' => $this->image ? Storage::disk('public')->url($this->image) : null,
            'published_at' => $this->published_at?->toIso8601String(),
            'author' => $this->whenLoaded('author', fn () => $this->author?->name),
            'content' => $this->when($this->withContent, $this->content),
        ];
    }
}
