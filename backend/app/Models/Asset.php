<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Storage;

class Asset extends Model
{
    protected $fillable = [
        'title',
        'disk',
        'file_path',
        'original_name',
        'alt_text',
        'description',
    ];

    protected $casts = [
        'size' => 'integer',
    ];

    /**
     * Shape exposed by the public API.
     */
    protected $visible = [
        'id',
        'title',
        'url',
        'kind',
        'mime_type',
        'size',
        'original_name',
        'alt_text',
        'description',
    ];

    protected $appends = ['url', 'kind'];

    protected static function booted(): void
    {
        static::creating(function (Asset $asset) {
            $asset->disk ??= config('assets.disk');

            if (is_null($asset->uploaded_by) && auth()->check()) {
                $asset->uploaded_by = auth()->id();
            }
        });

        // Read type and size from the stored file rather than trusting the browser.
        static::saving(function (Asset $asset) {
            if ($asset->isDirty('file_path') && $asset->file_path) {
                $disk = Storage::disk($asset->disk ?? config('assets.disk'));
                $asset->mime_type = $disk->mimeType($asset->file_path) ?: null;
                $asset->size = $disk->size($asset->file_path);
            }
        });

        // Replacing the file removes the old one from disk.
        static::updated(function (Asset $asset) {
            $old = $asset->getOriginal('file_path');

            if ($asset->wasChanged('file_path') && $old) {
                Storage::disk($asset->disk)->delete($old);
            }
        });

        static::deleted(function (Asset $asset) {
            Storage::disk($asset->disk)->delete($asset->file_path);
        });
    }

    public function pages(): BelongsToMany
    {
        return $this->belongsToMany(Page::class)->withTimestamps();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    protected function url(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->file_path) {
                return null;
            }

            $disk = $this->disk ?? config('assets.disk');
            $prefix = trim(config('assets.directory'), '/').'/';

            if ($disk === config('assets.disk') && $disk === 'public' && str_starts_with($this->file_path, $prefix)) {
                return rtrim(config('assets.public_url'), '/').'/'.substr($this->file_path, strlen($prefix));
            }

            return Storage::disk($disk)->url($this->file_path);
        });
    }

    /**
     * Broad category used for icons and for how the frontend renders the asset.
     */
    protected function kind(): Attribute
    {
        return Attribute::get(fn () => static::kindFor($this->mime_type));
    }

    public static function kindFor(?string $mime): string
    {
        return match (true) {
            $mime === null => 'file',
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'video/') => 'video',
            default => 'document',
        };
    }

    public function isImage(): bool
    {
        return $this->kind === 'image';
    }
}
