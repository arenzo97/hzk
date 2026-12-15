<?php

namespace App\Portal\Calendar\Modules;

use App\Models\CalendarModule;

/** Registry from a module's kind to its type class. A new type is one table, one class and one line here. */
final class ModuleTypes
{
    /** @var array<string, class-string<CalendarModuleType>> */
    private const TYPES = [
        'rota' => RotaModule::class,
        'text' => TextModule::class,
    ];

    public static function for(CalendarModule $module): CalendarModuleType
    {
        return app(self::TYPES[$module->kind->value]);
    }
}
