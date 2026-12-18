<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\CalendarModule;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarModules;
use App\Portal\Sections\SectionDirectory;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A section's Calendar settings (a side panel off the calendar's ⋯ menu): its modules, their order, names and sharing. Portal Admins only. */
class SectionCalendarSettings extends Component
{
    #[Locked]
    public string $sectionSlug = '';

    /** What the status region says after an auto-saved change, e.g. "Setlist moved to position 1 of 3" or "Saved: Setlist renamed to Songs". */
    #[Locked]
    public string $announcement = '';

    public function mount(string $sectionSlug): void
    {
        $this->sectionSlug = $sectionSlug;
        $this->section();
    }

    /** Re-resolved on every call: visible to the user (else 404) and managed by them (else 403). */
    public function section(): PortalSection
    {
        $section = app(SectionDirectory::class)->findForUser($this->user(), $this->sectionSlug);
        abort_unless($this->modules()->canManage($this->user(), $section), 403);

        return $section;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    private function modules(): CalendarModules
    {
        return app(CalendarModules::class);
    }

    private function module(PortalSection $section, int $id): CalendarModule
    {
        $module = $section->modules()->whereKey($id)->first();
        abort_if($module === null, 404);
        $module->setRelation('section', $section);

        return $module;
    }

    public function addModule(string $name): void
    {
        $module = $this->modules()->addText($this->user(), $this->section(), $name);
        $this->announcement = $module->name.' added';
    }

    /** Errors are keyed by the module ("names.{id}") so they show next to the row they belong to. */
    public function rename(int $id, string $name): void
    {
        $section = $this->section();
        $module = $this->module($section, $id);
        $old = $module->name;

        try {
            $this->modules()->rename($this->user(), $module, $name);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['names.'.$id => $e->errors()['name'] ?? $e->getMessage()]);
        }

        $new = (string) $section->modules()->whereKey($id)->value('name');
        $this->announcement = $old === $new ? 'Saved: '.$new : 'Saved: '.$old.' renamed to '.$new;
    }

    /** @param  array<int, int|string>  $ids */
    public function reorder(array $ids): void
    {
        $this->modules()->reorder($this->user(), $this->section(), array_values(array_map('intval', $ids)));
    }

    /** The keyboard and single-tap alternative to dragging: moves one module up (-1) or down (1); the ends stay put. */
    public function move(int $id, int $by): void
    {
        $section = $this->section();
        $ids = $section->modules()->pluck('id')->all();
        $from = array_search($id, $ids, true);
        $to = $from === false ? false : $from + ($by < 0 ? -1 : 1);

        if ($from === false || $to < 0 || $to >= count($ids)) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        $this->modules()->reorder($this->user(), $section, $ids);
        $this->announcement = $this->module($section, $id)->name.' moved to position '.($to + 1).' of '.count($ids);
    }

    public function delete(int $id): void
    {
        $section = $this->section();

        try {
            $this->modules()->delete($this->user(), $this->module($section, $id));
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /** @param  array<int, int|string>  $sectionIds */
    public function share(int $id, array $sectionIds): void
    {
        $section = $this->section();
        $module = $this->module($section, $id);
        $this->modules()->shareWith($this->user(), $module, array_values(array_map('intval', $sectionIds)));

        $names = $module->sharedWith()->orderBy('sort')->pluck('name');
        $this->announcement = 'Saved: '.$module->name.($names->isEmpty() ? ' is private' : ' shared with '.$names->join(', '));
    }

    public function render(): View
    {
        $section = $this->section();

        return view('livewire.portal.section-calendar-settings', [
            'modules' => $section->modules()->with('sharedWith:id,name,sort')->get(),
            'announcement' => $this->announcement,
            'others' => PortalSection::query()->active()->ordered()->whereKeyNot($section->getKey())->get(['id', 'name']),
        ]);
    }
}
