<?php

namespace App\Enums;

enum CalendarEntryType: string
{
    case Event = 'event';
    case Holiday = 'holiday';
}
