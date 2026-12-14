<?php

namespace App\Models;

use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use Database\Factories\PortalSectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PortalSection extends Model
{
    /** @use HasFactory<PortalSectionFactory> */
    use HasFactory;

    protected $fillable = ['name', 'slug', 'description', 'icon', 'sort', 'is_active'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (PortalSection $section): void {
            $section->modules()->create(['kind' => CalendarModuleKind::Rota, 'name' => 'Rota', 'sort' => 0]);
        });
    }

    public function modules(): HasMany
    {
        return $this->hasMany(CalendarModule::class)->orderBy('sort')->orderBy('id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'portal_section_person')
            ->using(PortalMembership::class)
            ->withPivot('role', 'tags', 'invited_by')
            ->withTimestamps();
    }

    public function pages(): BelongsToMany
    {
        return $this->belongsToMany(Page::class, 'portal_section_page')
            ->withPivot('sort')
            ->withTimestamps()
            ->orderByPivot('sort')
            ->orderByPivot('id');
    }

    public function rotas(): HasMany
    {
        return $this->hasMany(Rota::class);
    }

    public function admins(): BelongsToMany
    {
        return $this->members()->wherePivot('role', PortalRole::Admin->value);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('id');
    }
}
