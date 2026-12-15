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
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A section's Calendar settings (a side panel off the calendar's ⋯ menu): its modules, their order, names and sharing. Portal Admins only. */
class SectionCalendarSettings extends Component
{
    #[Locked]
    public string $sectionSlug = '';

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
        $this->modules()->addText($this->user(), $this->section(), $name);
    }

    public function rename(int $id, string $name): void
    {
        $section = $this->section();
        $this->modules()->rename($this->user(), $this->module($section, $id), $name);
    }

    /** @param  array<int, int|string>  $ids */
    public function reorder(array $ids): void
    {
        $this->modules()->reorder($this->user(), $this->section(), array_values(array_map('intval', $ids)));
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
        $this->modules()->shareWith($this->user(), $this->module($section, $id), array_values(array_map('intval', $sectionIds)));
    }

    public function render(): View
    {
        $section = $this->section();

        return view('livewire.portal.section-calendar-settings', [
            'modules' => $section->modules()->with('sharedWith:id,name,sort')->get(),
            'others' => PortalSection::query()->active()->ordered()->whereKeyNot($section->getKey())->get(['id', 'name']),
        ]);
    }
}
