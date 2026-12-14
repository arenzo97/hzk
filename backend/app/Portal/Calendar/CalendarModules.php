<?php

namespace App\Portal\Calendar;

use App\Enums\CalendarModuleKind;
use App\Enums\PortalRole;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\CalendarText;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** A section's calendar modules: Portal Admins add, name, order and share them, and write the text on entries. */
class CalendarModules
{
    public function __construct(private readonly SectionDirectory $sections) {}

    public function canManage(User $user, PortalSection $section): bool
    {
        return $this->sections->canManageMembers($user, $section);
    }

    /** Writing a section's text is for its own Portal Admins only (not ManageAllMembers). */
    public function canWrite(User $user, PortalSection $section): bool
    {
        return $section->is_active && $user->portalRoleIn($section) === PortalRole::Admin;
    }

    public function addText(User $by, PortalSection $section, string $name): CalendarModule
    {
        $this->authorise($by, $section);

        return $section->modules()->create([
            'kind' => CalendarModuleKind::Text,
            'name' => $this->validName($name),
            'sort' => (int) $section->modules()->max('sort') + 1,
        ]);
    }

    public function rename(User $by, CalendarModule $module, string $name): void
    {
        $this->authorise($by, $module->section);

        $module->update(['name' => $this->validName($name)]);
    }

    /** @param  list<int>  $moduleIds  the section's module ids in their new order */
    public function reorder(User $by, PortalSection $section, array $moduleIds): void
    {
        $this->authorise($by, $section);

        DB::transaction(function () use ($section, $moduleIds) {
            foreach (array_values($moduleIds) as $position => $id) {
                $section->modules()->whereKey($id)->update(['sort' => $position]);
            }
        });
    }

    public function delete(User $by, CalendarModule $module): void
    {
        $this->authorise($by, $module->section);

        if ($module->kind === CalendarModuleKind::Rota) {
            throw new InvalidArgumentException('The Rota module cannot be deleted.');
        }

        $module->delete();
    }

    /** @param  list<int>  $sectionIds  active sections other than the owner; anything else is ignored */
    public function shareWith(User $by, CalendarModule $module, array $sectionIds): void
    {
        $this->authorise($by, $module->section);

        $valid = PortalSection::query()
            ->active()
            ->whereKey($sectionIds)
            ->whereKeyNot($module->portal_section_id)
            ->pluck('id')
            ->all();

        $module->sharedWith()->sync($valid);
    }

    /** Only the module section's Portal Admins, on an upcoming entry that section is linked to. Blank removes the text. */
    public function saveText(User $by, CalendarModule $module, CalendarEntry $entry, ?string $html): void
    {
        if (! $this->canWrite($by, $module->section)) {
            throw new AuthorizationException('Only the team\'s Portal Admins can write its text.');
        }

        if ($module->kind !== CalendarModuleKind::Text) {
            throw new InvalidArgumentException('Only text modules hold text.');
        }

        if (! $entry->sections()->whereKey($module->portal_section_id)->exists()) {
            throw new InvalidArgumentException('That entry is not linked to this team.');
        }

        if ($entry->isPast()) {
            throw new InvalidArgumentException('Past entries cannot be changed.');
        }

        $clean = CalendarHtml::clean($html);
        $existing = CalendarText::query()->where('calendar_module_id', $module->getKey())->where('calendar_entry_id', $entry->getKey());

        if ($clean === null) {
            $existing->delete();

            return;
        }

        CalendarText::updateOrCreate(
            ['calendar_module_id' => $module->getKey(), 'calendar_entry_id' => $entry->getKey()],
            ['body' => $clean, 'updated_by' => $by->getKey()],
        );
    }

    private function authorise(User $by, PortalSection $section): void
    {
        if (! $this->canManage($by, $section)) {
            throw new AuthorizationException('Only Portal Admins can manage calendar modules.');
        }
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the module a name of up to 60 characters.']);
        }

        return $name;
    }
}
